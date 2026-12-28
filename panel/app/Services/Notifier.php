<?php

namespace App\Services;

use App\Models\Setting;
use App\Support\Redactor;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Email dan Telegram. Kegagalan (mis. tanpa internet) tidak pernah menghentikan proses utama. */
class Notifier
{
    /** @return array<string,bool> hasil per saluran yang aktif */
    public function send(string $subject, array $lines, ?array $only = null): array
    {
        $text = Redactor::clean(implode("\n", $lines));
        $out = [];
        foreach ($this->channels() as $ch) {
            if ($only !== null && ! in_array($ch, $only, true)) {
                continue;
            }
            try {
                $ch === 'email' ? $this->mail($subject, $text) : $this->telegram($subject, $text);
                $out[$ch] = true;
            } catch (Throwable $e) {
                // URL Telegram memuat token, jadi hanya jenis galat yang dicatat
                logger()->warning("Notifikasi {$ch} gagal: ".$e::class);
                $out[$ch] = false;
            }
        }

        return $out;
    }

    public function channels(): array
    {
        return array_keys(array_filter(['email' => $this->emails() !== [], 'telegram' => Setting::read('telegram_token') && Setting::read('telegram_chat_id')]));
    }

    private function emails(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) Setting::read('notify_emails'))),
            fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
    }

    private function mail(string $subject, string $text): void
    {
        Mail::raw($text."\n\n".config('app.url'), fn ($m) => $m->to($this->emails())->subject('[SSL] '.$subject));
    }

    private function telegram(string $subject, string $text): void
    {
        Http::timeout(8)->connectTimeout(4)->post('https://api.telegram.org/bot'.Setting::read('telegram_token').'/sendMessage',
            ['chat_id' => Setting::read('telegram_chat_id'), 'text' => "{$subject}\n{$text}"])->throw();
    }
}
