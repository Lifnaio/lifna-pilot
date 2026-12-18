<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\User;
use App\Services\Jira\AttachmentTooLarge;
use App\Services\Jira\JiraApp;
use App\Services\Jira\JiraAppUnavailable;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraNeedsReconnect;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use InvalidArgumentException;

/**
 * Shows a file attached to a task's Jira ticket inside Pilot, so people don't need to be signed in to Jira in the
 * browser. Files are fetched as the person looking (or as the Pilot app once the team turned it on), so nobody sees
 * a file Jira wouldn't show them, and passed straight through without being stored.
 */
class AttachmentPreview
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraApp $app,
    ) {}

    /**
     * Whether a listed file can be shown in Pilot: images, PDFs and text files up to the size limit.
     *
     * @param  array{filename: string, mime_type: string, size: int}  $file
     */
    public static function kind(array $file): ?string
    {
        $kind = TicketAttachments::kind($file['filename'], $file['mime_type']);

        return in_array($kind, ['image', 'pdf', 'text'], true) && $file['size'] <= self::MAX_BYTES ? $kind : null;
    }

    /**
     * Downloads one listed file and works out the type to serve it as from its bytes.
     *
     * @param  array{id: string, filename: string, mime_type: string, size: int}  $file
     * @return array{bytes: string, type: string}
     *
     * @throws InvalidArgumentException with a message for the person when it can't be shown
     */
    public function fetch(Task $task, array $file, User $viewer): array
    {
        $kind = self::kind($file) ?? throw new InvalidArgumentException("Pilot can't show this file. Open it in Jira instead.");
        $organisation = $task->project->organisation;
        $connection = $this->app->actor($organisation, $viewer);

        if (! $connection) {
            throw new InvalidArgumentException($organisation->usesJiraApp()
                ? $this->app->unavailableReason($organisation)
                : 'Link your Atlassian account under Jira settings to see ticket files in Pilot.');
        }

        try {
            $bytes = $this->jira->attachmentContent($connection, $organisation->jira_cloud_id, $file['id'], self::MAX_BYTES);
        } catch (AttachmentTooLarge) {
            throw new InvalidArgumentException('This file is larger than Pilot shows. Open it in Jira instead.');
        } catch (JiraAppUnavailable) {
            throw new InvalidArgumentException($this->app->unavailableReason($organisation));
        } catch (JiraNeedsReconnect) {
            throw new InvalidArgumentException('Jira no longer accepts your Atlassian sign-in. Link your account again under Jira settings.');
        } catch (RequestException|ConnectionException) {
            throw new InvalidArgumentException('Jira could not be reached. Please try again.');
        }

        if ($bytes === null) {
            throw new InvalidArgumentException('Jira says this file is gone, or you can no longer see it.');
        }

        // The bytes decide the type, never the name or what Jira reports, so an HTML or SVG file can't run in Pilot's pages.
        $sniffed = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';

        $type = match ($kind) {
            'image' => in_array($sniffed, TicketAttachments::IMAGE_TYPES, true) ? $sniffed : null,
            'pdf' => $sniffed === 'application/pdf' ? $sniffed : null,
            default => 'text/plain; charset=utf-8',
        };

        if ($type === null) {
            throw new InvalidArgumentException("This file isn't what its name says, so Pilot won't show it. Open it in Jira instead.");
        }

        return ['bytes' => $type === 'text/plain; charset=utf-8' ? mb_scrub($bytes, 'UTF-8') : $bytes, 'type' => $type];
    }
}
