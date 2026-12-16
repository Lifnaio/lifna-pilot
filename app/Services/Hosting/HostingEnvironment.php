<?php

namespace App\Services\Hosting;

use Carbon\CarbonImmutable;

/**
 * What Pilot shows about one environment. Holds no credentials: access passwords a platform returns
 * are reduced to $passwordProtected and dropped.
 */
final readonly class HostingEnvironment
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_BUILDING = 'building';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_INACTIVE = 'inactive';

    public function __construct(
        public string $id,
        public string $name,
        public string $status,
        public ?string $url,
        public bool $passwordProtected = false,
        public ?bool $lastDeploySucceeded = null,
        public ?CarbonImmutable $lastDeployAt = null,
        public ?string $consoleUrl = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'status' => $this->status,
            'url' => $this->url,
            'password_protected' => $this->passwordProtected,
            'last_deploy_succeeded' => $this->lastDeploySucceeded,
            'last_deploy_at' => $this->lastDeployAt?->toIso8601String(),
            'console_url' => $this->consoleUrl,
        ];
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            id: $data['id'],
            name: $data['name'],
            status: $data['status'],
            url: $data['url'],
            passwordProtected: $data['password_protected'],
            lastDeploySucceeded: $data['last_deploy_succeeded'],
            lastDeployAt: $data['last_deploy_at'] ? CarbonImmutable::parse($data['last_deploy_at']) : null,
            // Absent from entries cached before Pilot knew the hosting console's address.
            consoleUrl: $data['console_url'] ?? null,
        );
    }
}
