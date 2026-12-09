<?php

namespace App\Support\WhatsApp\Drivers;

use App\Support\WhatsApp\Contracts\WhatsAppDriver;
use Illuminate\Support\Facades\Log;

class LogDriver implements WhatsAppDriver
{
    public function sendText(string $to, string $message): array
    {
        Log::info('WhatsApp (log driver)', [
            'to' => $to,
            'message' => $message,
        ]);

        return [
            'sent' => true,
            'message_id' => 'log-'.now()->timestamp,
            'error' => null,
        ];
    }

    public function sendTemplate(string $to, array $template): array
    {
        Log::info('WhatsApp template (log driver)', [
            'to' => $to,
            'template' => $template['name'] ?? null,
            'components' => $template['components'] ?? [],
        ]);

        return [
            'sent' => true,
            'message_id' => 'log-template-'.now()->timestamp,
            'error' => null,
        ];
    }

    public function uploadMedia(string $path, string $mimeType, ?string $filename = null): array
    {
        Log::info('WhatsApp media upload (log driver)', [
            'path' => $path,
            'mime' => $mimeType,
            'filename' => $filename,
        ]);

        return [
            'ok' => true,
            'media_id' => 'log-media-'.now()->timestamp,
            'error' => null,
        ];
    }

    public function isConfigured(): bool
    {
        return true;
    }
}
