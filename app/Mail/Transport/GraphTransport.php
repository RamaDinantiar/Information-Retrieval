<?php

namespace App\Mail\Transport;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * Mengirim email lewat Microsoft Graph (`POST /users/{mailbox}/sendMail`) dengan OAuth 2.0 client credentials.
 *
 * Dipakai bila akun email kampus memakai MFA sehingga login SMTP kata sandi ditolak (`535 5.7.139`).
 * Tidak ada login pengguna: aplikasi memakai App registration di Entra ID dengan izin Mail.Send (Application),
 * yang sebaiknya dibatasi hanya ke mailbox pengirim (Application Access Policy). Lihat docs/12-serah-terima.md.
 *
 * Pesan dikirim sebagai MIME mentah, jadi HTML, teks, lampiran, dan header ikut tanpa dikonversi satu per satu.
 */
class GraphTransport extends AbstractTransport
{
    private const LOGIN_URL = 'https://login.microsoftonline.com';

    private const GRAPH_URL = 'https://graph.microsoft.com/v1.0';

    /** Token Graph berlaku sekitar 1 jam; sisakan margin supaya tidak terpakai saat hampir habis. */
    private const TOKEN_MARGIN_SECONDS = 300;

    public function __construct(
        private readonly string $tenantId,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $mailbox,
    ) {
        parent::__construct();
    }

    /**
     * @param  array<string, mixed>  $config  isi `mail.mailers.graph`
     */
    public static function fromConfig(array $config): self
    {
        $values = [
            'GRAPH_TENANT_ID' => (string) ($config['tenant_id'] ?? ''),
            'GRAPH_CLIENT_ID' => (string) ($config['client_id'] ?? ''),
            'GRAPH_CLIENT_SECRET' => (string) ($config['client_secret'] ?? ''),
            'GRAPH_MAIL_FROM' => (string) ($config['mailbox'] ?? ''),
        ];

        $missing = array_keys(array_filter($values, fn (string $value): bool => $value === ''));

        if ($missing !== []) {
            throw new InvalidArgumentException('Mailer "graph" belum lengkap. Isi di .env: '.implode(', ', $missing).'.');
        }

        return new self(...array_values($values));
    }

    protected function doSend(SentMessage $message): void
    {
        $mime = base64_encode($message->toString());

        try {
            $response = $this->deliver($mime);

            // Token tersimpan bisa ditolak (mis. dicabut); ambil yang baru dan coba satu kali lagi.
            if ($response->status() === 401) {
                Cache::forget($this->tokenKey());
                $response = $this->deliver($mime);
            }
        } catch (ConnectionException $e) {
            throw new TransportException('Tidak dapat menghubungi Microsoft Graph: '.$e->getMessage(), 0, $e);
        }

        // Graph menjawab 202 Accepted tanpa isi bila pesan diterima.
        if ($response->status() !== 202) {
            throw new TransportException(sprintf(
                'Microsoft Graph menolak pengiriman (HTTP %d): %s',
                $response->status(),
                $this->describeError($response),
            ));
        }
    }

    private function deliver(string $mimeBase64): Response
    {
        return Http::withToken($this->token())
            ->withBody($mimeBase64, 'text/plain')
            ->connectTimeout(10)
            ->timeout(30)
            ->post(self::GRAPH_URL.'/users/'.rawurlencode($this->mailbox).'/sendMail');
    }

    private function token(): string
    {
        $cached = Cache::get($this->tokenKey());

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = Http::asForm()
            ->connectTimeout(10)
            ->timeout(30)
            ->post(self::LOGIN_URL.'/'.rawurlencode($this->tenantId).'/oauth2/v2.0/token', [
                'grant_type' => 'client_credentials',
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'scope' => 'https://graph.microsoft.com/.default',
            ]);

        $token = $response->json('access_token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new TransportException('Gagal mengambil token Microsoft Graph (HTTP '.$response->status().'): '.$this->describeError($response));
        }

        $lifetime = (int) $response->json('expires_in', 3600);
        Cache::put($this->tokenKey(), $token, max(60, $lifetime - self::TOKEN_MARGIN_SECONDS));

        return $token;
    }

    /** Kunci cache dipisah per tenant dan aplikasi; secret tidak ikut disimpan di kuncinya. */
    private function tokenKey(): string
    {
        return 'graph-mail-token:'.sha1($this->tenantId.'|'.$this->clientId);
    }

    /** Ringkas kode dan pesan galat dari Graph atau Entra ID; tidak pernah memuat secret. */
    private function describeError(Response $response): string
    {
        $code = $response->json('error.code') ?? $response->json('error');
        $message = $response->json('error.message') ?? $response->json('error_description');

        $code = is_string($code) ? $code : 'tanpa kode';
        $message = is_string($message) ? strtok($message, "\r\n") : '';

        return trim($code.' '.mb_substr((string) $message, 0, 300));
    }

    public function __toString(): string
    {
        return 'graph://'.$this->mailbox;
    }
}
