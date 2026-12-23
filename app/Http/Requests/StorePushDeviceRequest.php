<?php

namespace App\Http\Requests;

use App\Services\Notifications\PushSettings;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StorePushDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'endpoint' => ['required', 'string', 'max:2000', function (string $attribute, mixed $value, Closure $fail) {
                if (! app(PushSettings::class)->allows($value)) {
                    $fail('This browser uses a push service Pilot doesn\'t know, so it can\'t send notifications to it.');
                }
            }],
            // An uncompressed P-256 point and a 16-byte secret, as every browser sends them.
            'keys.p256dh' => ['required', 'string', $this->bytes(65, "\x04")],
            'keys.auth' => ['required', 'string', $this->bytes(16)],
            'touch' => ['sometimes', 'boolean'],
        ];
    }

    private function bytes(int $length, string $start = ''): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($length, $start) {
            $decoded = base64_decode(strtr((string) $value, '-_', '+/'), true);

            if ($decoded === false || strlen($decoded) !== $length || ! str_starts_with($decoded, $start)) {
                $fail('The browser sent an incomplete subscription. Turn notifications off and on again.');
            }
        };
    }
}
