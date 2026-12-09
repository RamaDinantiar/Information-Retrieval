<?php

namespace Tests\Feature;

use App\Mail\Transport\GraphTransport;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * Mailer "graph": email lewat Microsoft Graph (OAuth 2.0 client credentials).
 * Semua panggilan jaringan dipalsukan; tes ini tidak menyentuh Microsoft.
 */
class GraphMailTest extends TestCase
{
    private const TOKEN_URL = 'login.microsoftonline.com/tenant-123/oauth2/v2.0/token';

    private const SEND_URL = 'graph.microsoft.com/v1.0/users/lab.ir%40itpln.ac.id/sendMail';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'graph',
            'mail.from.address' => 'lab.ir@itpln.ac.id',
            'mail.mailers.graph' => [
                'transport' => 'graph',
                'tenant_id' => 'tenant-123',
                'client_id' => 'client-456',
                'client_secret' => 'rahasia-789',
                'mailbox' => 'lab.ir@itpln.ac.id',
            ],
        ]);

        Cache::flush();
        Mail::purge('graph');
    }

    private function fakeGraph(int $sendStatus = 202, array $sendBody = []): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'token-abc', 'expires_in' => 3599]),
            self::SEND_URL => Http::response($sendBody, $sendStatus),
        ]);
    }

    private function send(string $body = 'Kode OTP Anda: 123456'): void
    {
        Mail::raw($body, fn ($message) => $message->to('praktikan@itpln.ac.id')->subject('Kode reset password'));
    }

    public function test_it_requests_a_token_and_sends_the_message_as_mime(): void
    {
        $this->fakeGraph();

        $this->send();

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), self::TOKEN_URL)) {
                return false;
            }

            $data = $request->data();

            return $data['grant_type'] === 'client_credentials'
                && $data['client_id'] === 'client-456'
                && $data['client_secret'] === 'rahasia-789'
                && $data['scope'] === 'https://graph.microsoft.com/.default';
        });

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), self::SEND_URL)) {
                return false;
            }

            $mime = base64_decode($request->body(), true);

            return $request->hasHeader('Authorization', 'Bearer token-abc')
                && str_starts_with($request->header('Content-Type')[0], 'text/plain')
                && $mime !== false
                && str_contains($mime, 'Subject: Kode reset password')
                && str_contains($mime, 'praktikan@itpln.ac.id')
                && str_contains($mime, 'Kode OTP Anda: 123456');
        });
    }

    public function test_the_token_is_cached_between_messages(): void
    {
        $this->fakeGraph();

        $this->send();
        $this->send();

        Http::assertSentCount(3); // 1 token + 2 pengiriman
    }

    public function test_a_rejected_token_is_refreshed_once(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::sequence()
                ->push(['access_token' => 'token-lama', 'expires_in' => 3599])
                ->push(['access_token' => 'token-baru', 'expires_in' => 3599]),
            self::SEND_URL => Http::sequence()
                ->push(['error' => ['code' => 'InvalidAuthenticationToken']], 401)
                ->push([], 202),
        ]);

        $this->send();

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), self::SEND_URL)
            && $request->hasHeader('Authorization', 'Bearer token-baru'));
    }

    public function test_graph_errors_are_reported_with_code_and_without_the_secret(): void
    {
        $this->fakeGraph(403, ['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access is denied.']]);

        try {
            $this->send();
            $this->fail('Pengiriman seharusnya gagal.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('HTTP 403', $e->getMessage());
            $this->assertStringContainsString('ErrorAccessDenied', $e->getMessage());
            $this->assertStringNotContainsString('rahasia-789', $e->getMessage());
        }
    }

    public function test_token_failures_explain_the_cause_without_the_secret(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response([
                'error' => 'invalid_client',
                'error_description' => "AADSTS7000215: Invalid client secret provided.\r\nTrace ID: x",
            ], 401),
        ]);

        try {
            $this->send();
            $this->fail('Pengiriman seharusnya gagal.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('Gagal mengambil token', $e->getMessage());
            $this->assertStringContainsString('AADSTS7000215', $e->getMessage());
            $this->assertStringNotContainsString('Trace ID', $e->getMessage());
            $this->assertStringNotContainsString('rahasia-789', $e->getMessage());
        }
    }

    public function test_incomplete_configuration_names_the_missing_variables(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('GRAPH_CLIENT_SECRET, GRAPH_MAIL_FROM');

        GraphTransport::fromConfig(['tenant_id' => 'a', 'client_id' => 'b']);
    }
}
