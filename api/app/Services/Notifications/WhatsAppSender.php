<?php

namespace App\Services\Notifications;

use App\Models\Notification;
use Illuminate\Support\Facades\Http;

/**
 * SRS 21 - Delivery on the WhatsApp channel, via Meta's Cloud API.
 *
 * Talks to Meta directly. The notification table already holds the message,
 * the recipient and the retry state, so a reseller in between would add a
 * per-message fee, a second set of credentials and a second thing to be down,
 * in exchange for an inbox this system does not need: every message it sends
 * is one-way.
 *
 * **Everything goes out as a template.** A business-initiated message - which
 * every reminder is - may not be free text. Meta only accepts free text inside
 * the 24 hours after the member writes to you. So `body` is not sent as the
 * message; it is sent as a parameter of a template Meta has approved, and the
 * mapping from notification type to template lives in config/gms.php.
 */
class WhatsAppSender
{
    public function send(Notification $notification): void
    {
        $to = $this->normalise((string) $notification->recipient);

        if ($to === null) {
            $notification->markFailed('No usable phone number on file.');

            return;
        }

        $template = $this->template($notification);

        if ($template === null) {
            $notification->markFailed("No WhatsApp template configured for {$notification->type}.");

            return;
        }

        $config = config('gms.whatsapp');

        $response = Http::withToken((string) $config['token'])
            ->timeout((int) $config['http_timeout'])
            ->acceptJson()
            ->post(
                sprintf(
                    'https://graph.facebook.com/%s/%s/messages',
                    $config['api_version'],
                    $config['phone_number_id'],
                ),
                [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $to,
                    'type' => 'template',
                    'template' => [
                        'name' => $template['name'],
                        'language' => ['code' => $template['language']],
                        'components' => [[
                            'type' => 'body',
                            'parameters' => array_map(
                                fn (string $value) => ['type' => 'text', 'text' => $value],
                                $this->parameters($notification, $template['params']),
                            ),
                        ]],
                    ],
                ],
            );

        if ($response->failed()) {
            /*
             * Meta puts the useful part in error.message and the reason a
             * human needs in error.error_data.details - "template name does
             * not exist", "re-engagement message", "invalid parameter count".
             * Taking only the HTTP status would record "400" against every
             * one of them.
             */
            $notification->markFailed(
                (string) ($response->json('error.error_data.details')
                    ?? $response->json('error.message')
                    ?? "WhatsApp API returned {$response->status()}."),
            );

            return;
        }

        $notification->markSent();
    }

    /**
     * A local number as Meta wants it: country code, no plus, no leading zero.
     *
     * Members are entered at the desk as 077 123 4567, sometimes with spaces
     * or dashes, occasionally already as +94. Sending any of those forms
     * unchanged is accepted by the API and then silently delivered nowhere.
     */
    private function normalise(string $number): ?string
    {
        $digits = preg_replace('/\D+/', '', $number) ?? '';
        $country = (string) config('gms.whatsapp.country_code');

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '00')) {
            // 0094771234567 - the old international prefix, still typed by
            // hand. Checked before the single zero below, which would read
            // the second zero as a local trunk code and prepend 94 to a
            // number that already has it.
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            // 0771234567 -> 94771234567
            $digits = $country.substr($digits, 1);
        } elseif (! str_starts_with($digits, $country)) {
            // 771234567, typed without the leading zero.
            $digits = $country.$digits;
        }

        // Shorter than a country code plus a subscriber number is a typo, and
        // a number that long is not a phone number.
        return strlen($digits) >= 10 && strlen($digits) <= 15 ? $digits : null;
    }

    /** @return array{name:string, language:string, params:array<int,string>}|null */
    private function template(Notification $notification): ?array
    {
        $template = config("gms.whatsapp.templates.{$notification->type}");

        return is_array($template) && filled($template['name'] ?? null) ? $template : null;
    }

    /**
     * Fill the template's placeholders, in order.
     *
     * @param  array<int,string>  $keys
     * @return array<int,string>
     */
    private function parameters(Notification $notification, array $keys): array
    {
        $data = $notification->data ?? [];

        return array_map(function (string $key) use ($notification, $data) {
            $value = match ($key) {
                'member_name' => $notification->member?->full_name,
                'body' => $notification->body,
                'subject' => $notification->subject,
                default => $data[$key] ?? null,
            };

            /*
             * Meta rejects a parameter containing a newline, a tab or four or
             * more consecutive spaces, with an error that names neither the
             * parameter nor the character. Collapsing whitespace here costs
             * nothing and removes a failure that is miserable to diagnose.
             */
            return trim((string) preg_replace('/\s+/u', ' ', (string) $value));
        }, $keys);
    }
}
