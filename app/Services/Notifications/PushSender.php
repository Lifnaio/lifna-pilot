<?php

namespace App\Services\Notifications;

use App\Models\PushDevice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;
use Throwable;

/** Encrypts one message for one device and hands it to that browser's push service. Never throws. */
class PushSender
{
    public const SENT = 'sent';

    /** The push service was busy or out of reach: worth trying again. */
    public const LATER = 'later';

    /** The subscription no longer exists. */
    public const GONE = 'gone';

    /** Something is wrong with the message or this installation's keys, so the same message would be refused again. */
    public const REFUSED = 'refused';

    /** News about a task is old by the next day, so a device that was off that long just opens Pilot to its bell. */
    private const KEEP_SECONDS = 86400;

    /** The client is given in NotificationServiceProvider: short timeouts and no redirects. */
    public function __construct(private readonly PushSettings $settings, private readonly ClientInterface $client) {}

    /** @param  array{title: string, body: string, tag: string, url: string, badge: array{stream: string, version: int, count: int}}  $message */
    public function send(PushDevice $device, array $message): string
    {
        // Checked again here, so an address stored before the list changed is never called.
        if (! $this->settings->enabled() || ! $this->settings->allows($device->endpoint)) {
            return self::REFUSED;
        }

        try {
            $report = $this->webPush()->sendOneNotification(
                new Subscription($device->endpoint, $device->public_key, $device->auth_token, ContentEncoding::aes128gcm),
                json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                // The same topic replaces a message about the same task that is still waiting for the device to wake.
                ['TTL' => self::KEEP_SECONDS, 'urgency' => 'high', 'topic' => substr(hash('sha256', $message['tag']), 0, 32)],
            );
        } catch (Throwable $e) {
            Log::warning('Could not prepare a push notification', ['device_id' => $device->id, 'error' => $e->getMessage()]);

            return self::REFUSED;
        }

        $status = $report->getResponse()?->getStatusCode();

        if ($report->isSuccess()) {
            return self::SENT;
        }

        if (in_array($status, [404, 410], true)) {
            $device->stop(PushDevice::EXPIRED);

            return self::GONE;
        }

        // The address stays out of the log: with the keys it is all anyone needs to reach the device.
        Log::warning('A push service did not accept a notification', ['device_id' => $device->id, 'service' => parse_url($device->endpoint, PHP_URL_HOST), 'status' => $status]);

        return $status === null || $status === 429 || $status >= 500 ? self::LATER : self::REFUSED;
    }

    private function webPush(): WebPush
    {
        $auth = ['VAPID' => [
            'subject' => config('pilot.push.subject'),
            'publicKey' => $this->settings->publicKey(),
            'privateKey' => config('pilot.push.private_key'),
        ]];

        return new class($auth, [], $this->client) extends WebPush
        {
            // Apple asks for a signed token to be reused for an hour, not made for each message. It lasts twelve.
            protected function getVAPIDHeaders(string $audience, ContentEncoding $contentEncoding, array $vapid): ?array
            {
                return Cache::remember('pilot:push-token:'.hash('sha256', $audience.$vapid['subject'].$vapid['publicKey'].$contentEncoding->value), now()->addHours(2),
                    fn () => parent::getVAPIDHeaders($audience, $contentEncoding, $vapid));
            }
        };
    }
}
