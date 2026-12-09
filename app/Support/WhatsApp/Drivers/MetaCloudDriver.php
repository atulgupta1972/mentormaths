<?php

namespace App\Support\WhatsApp\Drivers;

use App\Support\WhatsApp\Contracts\WhatsAppDriver;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MetaCloudDriver implements WhatsAppDriver
{
    public function sendText(string $to, string $message): array
    {
        return $this->postMessage($to, [
            'type' => 'text',
            'text' => [
                'preview_url' => true,
                'body' => $message,
            ],
        ]);
    }

    public function sendTemplate(string $to, array $template): array
    {
        return $this->postMessage($to, [
            'type' => 'template',
            'template' => [
                'name' => $template['name'],
                'language' => ['code' => $template['language']],
                'components' => $template['components'],
            ],
        ]);
    }

    public function uploadMedia(string $path, string $mimeType, ?string $filename = null): array
    {
        $phoneNumberId = config('whatsapp.meta.phone_number_id');
        $accessToken = config('whatsapp.meta.access_token');
        $apiVersion = config('whatsapp.meta.api_version', 'v21.0');

        if (! $phoneNumberId || ! $accessToken) {
            return ['ok' => false, 'media_id' => null, 'error' => 'not_configured'];
        }

        if (! is_file($path) || ! is_readable($path)) {
            return ['ok' => false, 'media_id' => null, 'error' => 'file_missing'];
        }

        $url = "https://graph.facebook.com/{$apiVersion}/{$phoneNumberId}/media";
        $filename = $filename ?: basename($path);

        try {
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->attach('file', file_get_contents($path), $filename, ['Content-Type' => $mimeType])
                ->post($url, [
                    'messaging_product' => 'whatsapp',
                    'type' => $mimeType,
                ]);

            if ($response->successful()) {
                $mediaId = $response->json('id');

                return [
                    'ok' => true,
                    'media_id' => is_string($mediaId) ? $mediaId : null,
                    'error' => null,
                ];
            }

            $error = $response->json('error.message') ?? $response->body();

            Log::warning('WhatsApp Meta media upload failed.', [
                'status' => $response->status(),
                'error' => $error,
                'filename' => $filename,
            ]);

            return [
                'ok' => false,
                'media_id' => null,
                'error' => is_string($error) ? $error : 'upload_failed',
            ];
        } catch (\Throwable $e) {
            Log::error('WhatsApp Meta media upload exception.', [
                'error' => $e->getMessage(),
                'filename' => $filename,
            ]);

            return ['ok' => false, 'media_id' => null, 'error' => 'upload_failed'];
        }
    }

    public function isConfigured(): bool
    {
        return filled(config('whatsapp.meta.phone_number_id'))
            && filled(config('whatsapp.meta.access_token'));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{sent: bool, message_id: ?string, error: ?string}
     */
    private function postMessage(string $to, array $payload): array
    {
        $phoneNumberId = config('whatsapp.meta.phone_number_id');
        $accessToken = config('whatsapp.meta.access_token');
        $apiVersion = config('whatsapp.meta.api_version', 'v21.0');

        if (! $phoneNumberId || ! $accessToken) {
            return [
                'sent' => false,
                'message_id' => null,
                'error' => 'not_configured',
            ];
        }

        $url = "https://graph.facebook.com/{$apiVersion}/{$phoneNumberId}/messages";

        try {
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->post($url, array_merge([
                    'messaging_product' => 'whatsapp',
                    'to' => $to,
                ], $payload));

            if ($response->successful()) {
                $messageId = $response->json('messages.0.id');

                return [
                    'sent' => true,
                    'message_id' => is_string($messageId) ? $messageId : null,
                    'error' => null,
                ];
            }

            $error = $response->json('error.message') ?? $response->body();

            Log::warning('WhatsApp Meta API send failed.', [
                'to' => $to,
                'status' => $response->status(),
                'error' => $error,
            ]);

            return [
                'sent' => false,
                'message_id' => null,
                'error' => is_string($error) ? $error : 'send_failed',
            ];
        } catch (\Throwable $e) {
            Log::error('WhatsApp Meta API exception.', [
                'to' => $to,
                'error' => $e->getMessage(),
            ]);

            return [
                'sent' => false,
                'message_id' => null,
                'error' => 'send_failed',
            ];
        }
    }
}
