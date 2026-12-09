<?php

declare(strict_types=1);

namespace Agovena\Extensions\Pterodactyl;

use App\Agovena\Extensions\ExtensionSettingsRepository;
use App\Agovena\Security\OutboundHttpUrlValidator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Throwable;

final class HttpPterodactylApi implements PterodactylApi
{
    public const PANEL_VERSION_AUTO = 'auto';

    public const PANEL_VERSION_V1 = 'v1';

    public const PANEL_VERSION_V2 = 'v2';

    private const ACCEPT_V1 = 'application/vnd.pterodactyl.v1+json';

    private const ACCEPT_JSON = 'application/json';

    private const DETECTED_VERSION_TTL_SECONDS = 300;

    /** @param array<string, mixed> $connection */
    private readonly ExtensionSettingsRepository $settings;

    private readonly OutboundHttpUrlValidator $urlValidator;

    private readonly ?array $connection;

    private ?string $detectedVersion = null;

    /** @param array<string, mixed>|OutboundHttpUrlValidator $urlValidatorOrConnection */
    public function __construct(
        ExtensionSettingsRepository $settings,
        OutboundHttpUrlValidator|array $urlValidatorOrConnection = [],
        ?array $connection = null,
    ) {
        $this->settings = $settings;
        $this->urlValidator = is_array($urlValidatorOrConnection)
            ? app(OutboundHttpUrlValidator::class)
            : $urlValidatorOrConnection;
        $this->connection = is_array($urlValidatorOrConnection) ? $urlValidatorOrConnection : $connection;
    }

    public function withConnection(array $settings): PterodactylApi
    {
        return new self($this->settings, $this->urlValidator, $settings !== [] ? $settings : null);
    }

    public function connectionTest(): array
    {
        return $this->application('GET', '/api/application/servers', ['per_page' => 1]);
    }

    public function getLocations(): array
    {
        return $this->applicationCollection('/api/application/locations');
    }

    /**
     * Panel 2.0 removed nests from the Application API and groups eggs with
     * tags instead, so on 2.0 the "nest" rows are tags.
     */
    public function getNests(): array
    {
        if ($this->panelVersion() === self::PANEL_VERSION_V2) {
            return $this->applicationCollection('/api/application/tags');
        }

        return $this->applicationCollection('/api/application/nests');
    }

    public function getEggs(int $nestId): array
    {
        if ($nestId < 1) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.invalid_egg');
        }

        if ($this->panelVersion() === self::PANEL_VERSION_V2) {
            $tag = $this->resolveTag($nestId);

            return $this->applicationCollection('/api/application/eggs', [
                'filter' => ['tag' => $tag['slug']],
            ]);
        }

        return $this->applicationCollection('/api/application/nests/'.$nestId.'/eggs');
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    private function applicationCollection(string $path, array $query = []): array
    {
        $items = [];
        $page = 1;
        $totalPages = 1;

        do {
            $payload = $this->application('GET', $path, $query + ['per_page' => 100, 'page' => $page]);
            $data = $payload['data'] ?? null;
            $pagination = $payload['meta']['pagination'] ?? [];
            if (! is_array($data) || ! array_is_list($data) || ! is_array($pagination)) {
                throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
            }

            foreach ($data as $row) {
                $attributes = is_array($row) ? ($row['attributes'] ?? $row) : null;
                if (! is_array($attributes) || $this->positiveInteger($attributes['id'] ?? null) === null) {
                    throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
                }
                $items[] = $attributes;
            }

            $totalPages = max(1, (int) ($pagination['total_pages'] ?? $page));
            $page++;
        } while ($page <= min($totalPages, 100));

        return $items;
    }

    public function getDeployableNodes(int $locationId, int $memory, int $disk): array
    {
        $nodes = [];
        $page = 1;
        $totalPages = 1;

        do {
            // The official NodeController only allows uuid, name, fqdn and
            // daemon_token_id filters, so location scoping happens here.
            $payload = $this->application('GET', '/api/application/nodes', [
                'per_page' => 100,
                'page' => $page,
            ]);
            $items = $payload['data'] ?? [];
            $pagination = $payload['meta']['pagination'] ?? [];
            if (! is_array($items) || ! array_is_list($items) || ! is_array($pagination)) {
                throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
            }

            foreach ($items as $item) {
                $attributes = is_array($item) ? ($item['attributes'] ?? $item) : null;
                if (! is_array($attributes) || ! $this->isDeployableNode($attributes)) {
                    continue;
                }
                $nodeLocationId = $this->positiveInteger($attributes['location_id'] ?? null);
                if ($nodeLocationId === null) {
                    throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
                }
                if ($nodeLocationId !== $locationId) {
                    continue;
                }
                $nodeId = $this->positiveInteger($attributes['id'] ?? null);
                if ($nodeId === null) {
                    throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
                }

                $capacity = $this->nodeCapacity($attributes, $memory, $disk);
                if ($capacity > 0) {
                    $nodes[] = [
                        'id' => $nodeId,
                        'capacity' => $capacity,
                        'attributes' => $attributes,
                    ];
                }
            }

            $totalPages = max(1, (int) ($pagination['total_pages'] ?? $page));
            $page++;
        } while ($page <= min($totalPages, 100));

        return $nodes;
    }

    /**
     * Automatic deployment (FindViableNodesService) only places servers on
     * public nodes, so private or maintenance nodes are never sellable stock.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function isDeployableNode(array $attributes): bool
    {
        if (! array_key_exists('maintenance_mode', $attributes) || ! array_key_exists('public', $attributes)) {
            return false;
        }

        $maintenance = filter_var($attributes['maintenance_mode'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $public = filter_var($attributes['public'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $maintenance === false && $public === true;
    }

    private function positiveInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (! is_string($value) || preg_match('/^[1-9][0-9]*$/D', $value) !== 1) {
            return null;
        }

        $value = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $value === false ? null : $value;
    }

    public function getCapacityVector(int $locationId): array
    {
        $memory = 0;
        $disk = 0;
        foreach ($this->getDeployableNodes($locationId, 1, 1) as $node) {
            $attributes = is_array($node['attributes'] ?? null) ? $node['attributes'] : [];
            $resources = $this->nodeAvailableResources($attributes);
            $memory += $resources['memory'];
            $disk += $resources['disk'];
        }

        return ['memory' => $memory, 'disk' => $disk];
    }

    /** @param array<string, mixed> $attributes @return array{memory: int, disk: int} */
    private function nodeAvailableResources(array $attributes): array
    {
        $totalMemory = $this->numeric($attributes['memory'] ?? null);
        $totalDisk = $this->numeric($attributes['disk'] ?? null);
        $memoryOverallocate = $this->numeric($attributes['memory_overallocate'] ?? null);
        $diskOverallocate = $this->numeric($attributes['disk_overallocate'] ?? null);
        $allocated = $attributes['allocated_resources'] ?? [];
        $allocatedMemory = is_array($allocated) ? $this->numeric($allocated['memory'] ?? null) : null;
        $allocatedDisk = is_array($allocated) ? $this->numeric($allocated['disk'] ?? null) : null;
        if (! $this->validCapacityNumber($totalMemory)
            || ! $this->validCapacityNumber($totalDisk)
            || ! $this->validCapacityNumber($allocatedMemory)
            || ! $this->validCapacityNumber($allocatedDisk)
            || ! $this->validOverallocate($memoryOverallocate)
            || ! $this->validOverallocate($diskOverallocate)
        ) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
        }

        $maxMemory = $this->deploymentLimit($totalMemory, $memoryOverallocate);
        $maxDisk = $this->deploymentLimit($totalDisk, $diskOverallocate);

        return [
            'memory' => (int) floor(max(0, $maxMemory - $allocatedMemory)),
            'disk' => (int) floor(max(0, $maxDisk - $allocatedDisk)),
        ];
    }

    /** @param array<string, mixed> $attributes */
    private function nodeCapacity(array $attributes, int $memory, int $disk): int
    {
        if ($memory < 1 || $disk < 1) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
        }
        $totalMemory = $this->numeric($attributes['memory'] ?? null);
        $totalDisk = $this->numeric($attributes['disk'] ?? null);
        $memoryOverallocate = $this->numeric($attributes['memory_overallocate'] ?? null);
        $diskOverallocate = $this->numeric($attributes['disk_overallocate'] ?? null);
        $allocated = $attributes['allocated_resources'] ?? [];
        $allocatedMemory = is_array($allocated) ? $this->numeric($allocated['memory'] ?? null) : null;
        $allocatedDisk = is_array($allocated) ? $this->numeric($allocated['disk'] ?? null) : null;
        if (! $this->validCapacityNumber($totalMemory)
            || ! $this->validCapacityNumber($totalDisk)
            || ! $this->validCapacityNumber($allocatedMemory)
            || ! $this->validCapacityNumber($allocatedDisk)
            || ! $this->validOverallocate($memoryOverallocate)
            || ! $this->validOverallocate($diskOverallocate)
        ) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
        }

        $maxMemory = $this->deploymentLimit($totalMemory, $memoryOverallocate);
        $maxDisk = $this->deploymentLimit($totalDisk, $diskOverallocate);

        $freeMemory = max(0, $maxMemory - $allocatedMemory);
        $freeDisk = max(0, $maxDisk - $allocatedDisk);

        return min(
            (int) floor($freeMemory / $memory),
            (int) floor($freeDisk / $disk),
        );
    }

    /**
     * Mirrors FindViableNodesService: total * (1 + overallocate / 100).
     * A negative overallocate is not treated as unlimited by deployment.
     */
    private function deploymentLimit(float $total, float $overallocate): float
    {
        return $total * (1 + ($overallocate / 100));
    }

    private function numeric(mixed $value): ?float
    {
        if (! (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)))) {
            return null;
        }

        $numeric = (float) $value;

        return is_finite($numeric) ? $numeric : null;
    }

    private function validCapacityNumber(?float $value): bool
    {
        return $value !== null && is_finite($value) && $value >= 0;
    }

    private function validOverallocate(?float $value): bool
    {
        return $value !== null && is_finite($value) && $value >= -1;
    }

    public function findServerByExternalId(string $externalId): ?array
    {
        // The 2.0 external id route documents no include parameter.
        $query = $this->panelVersion() === self::PANEL_VERSION_V2
            ? []
            : ['include' => 'node,user,nest,egg,allocations'];

        try {
            return $this->unwrapServer(
                $this->application('GET', '/api/application/servers/external/'.rawurlencode($externalId), $query),
            );
        } catch (PterodactylProviderException $exception) {
            if ($exception->status === 404) {
                return null;
            }

            throw $exception;
        }
    }

    public function getServer(int $serverId): array
    {
        // Servers on 2.0 have no nest relationship to include.
        $include = $this->panelVersion() === self::PANEL_VERSION_V2
            ? 'node,user,egg,allocations'
            : 'node,user,nest,egg,allocations';

        return $this->unwrapServer(
            $this->application('GET', '/api/application/servers/'.$serverId, [
                'include' => $include,
            ]),
        );
    }

    public function getEgg(int $nestId, int $eggId): array
    {
        if ($this->panelVersion() === self::PANEL_VERSION_V2) {
            return $this->getTaggedEgg($nestId, $eggId);
        }

        $payload = $this->application('GET', '/api/application/nests/'.$nestId.'/eggs/'.$eggId, [
            'include' => 'variables',
        ]);
        $attributes = $this->unwrap($payload);
        $attributes['relationships'] = $this->normalizeRelationships($payload);

        return $attributes;
    }

    /**
     * The 1.x nested egg route proves the egg belongs to the nest. On 2.0 the
     * egg is fetched directly, so tag membership is checked here instead.
     *
     * @return array<string, mixed>
     */
    private function getTaggedEgg(int $groupId, int $eggId): array
    {
        if ($groupId < 1 || $eggId < 1) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.invalid_egg');
        }

        $payload = $this->application('GET', '/api/application/eggs/'.$eggId, [
            'include' => 'variables,tags',
        ]);
        $attributes = $this->unwrap($payload);
        if ($this->positiveInteger($attributes['id'] ?? null) !== $eggId) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
        }
        $relationships = $this->normalizeRelationships($payload);
        $tags = $relationships['tags']['data'] ?? null;
        if (! is_array($tags) || ! array_is_list($tags)) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
        }

        $tagIds = [];
        $legacyNestIds = [];
        foreach ($tags as $tag) {
            $tagAttributes = is_array($tag) ? ($tag['attributes'] ?? $tag) : null;
            $tagId = is_array($tagAttributes) ? $this->positiveInteger($tagAttributes['id'] ?? null) : null;
            if ($tagId === null) {
                throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
            }
            $tagIds[] = $tagId;
            $legacyNestId = $this->positiveInteger($tagAttributes['legacy_nest_id'] ?? null);
            if ($legacyNestId !== null) {
                $legacyNestIds[] = $legacyNestId;
            }
        }

        $isMember = in_array($groupId, $tagIds, true)
            || (in_array($groupId, $legacyNestIds, true) && $this->findTag($groupId) === null);
        if (! $isMember) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.invalid_egg');
        }

        $attributes['relationships'] = $relationships;

        return $attributes;
    }

    /**
     * Resolves a stored group id to a 2.0 tag. A tag id wins; otherwise the id
     * is treated as a 1.x nest id that the upgrade kept as legacy_nest_id.
     *
     * @return array{id: int, slug: string}
     */
    private function resolveTag(int $groupId): array
    {
        $tag = $this->findTag($groupId);
        if ($tag === null) {
            $matches = array_values(array_filter(
                $this->applicationCollection('/api/application/tags'),
                fn (array $candidate): bool => $this->positiveInteger($candidate['legacy_nest_id'] ?? null) === $groupId,
            ));
            if (count($matches) !== 1) {
                throw PterodactylProviderException::failed('pterodactyl::messages.errors.invalid_egg');
            }
            $tag = $matches[0];
        }

        $id = $this->positiveInteger($tag['id'] ?? null);
        $slug = $tag['slug'] ?? null;
        if ($id === null || ! is_string($slug) || trim($slug) === '') {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
        }

        return ['id' => $id, 'slug' => trim($slug)];
    }

    /** @return array<string, mixed>|null */
    private function findTag(int $tagId): ?array
    {
        try {
            return $this->unwrap($this->application('GET', '/api/application/tags/'.$tagId));
        } catch (PterodactylProviderException $exception) {
            if ($exception->status === 404) {
                return null;
            }

            throw $exception;
        }
    }

    public function createServer(array $payload): array
    {
        if ($this->panelVersion() === self::PANEL_VERSION_V2) {
            // 2.0 derives the egg group from tags; the create request has no nest field.
            unset($payload['nest']);
        }

        return $this->unwrapServer(
            $this->application('POST', '/api/application/servers', body: $payload),
        );
    }

    public function suspend(int $serverId): void
    {
        $this->application('POST', '/api/application/servers/'.$serverId.'/suspend');
    }

    public function unsuspend(int $serverId): void
    {
        $this->application('POST', '/api/application/servers/'.$serverId.'/unsuspend');
    }

    public function delete(int $serverId): void
    {
        $this->application('DELETE', '/api/application/servers/'.$serverId);
    }

    public function updateBuild(int $serverId, array $payload): array
    {
        return $this->unwrapServerMutation(
            $this->application('PATCH', '/api/application/servers/'.$serverId.'/build', body: $payload),
        );
    }

    public function updateStartup(int $serverId, array $payload): array
    {
        return $this->unwrapServerMutation(
            $this->application('PATCH', '/api/application/servers/'.$serverId.'/startup', body: $payload),
        );
    }

    public function clientServer(string $identifier): array
    {
        return $this->unwrap(
            $this->client('GET', '/api/client/servers/'.rawurlencode($identifier)),
        );
    }

    public function power(string $identifier, string $signal): void
    {
        $this->client('POST', '/api/client/servers/'.rawurlencode($identifier).'/power', body: [
            'signal' => $signal,
        ]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    private function application(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $accept = $this->panelVersion() === self::PANEL_VERSION_V2 ? self::ACCEPT_JSON : self::ACCEPT_V1;

        return $this->request($method, $path, $this->applicationKey(), $query, $body, $accept);
    }

    /**
     * Resolves the configured panel version. "auto" probes the Application API
     * once: 1.x still routes /nests, 2.0 removed it (404) and routes /tags.
     */
    private function panelVersion(): string
    {
        $configured = strtolower(trim((string) $this->setting('panel_version', self::PANEL_VERSION_AUTO)));
        if ($configured === '') {
            $configured = self::PANEL_VERSION_AUTO;
        }
        if ($configured === self::PANEL_VERSION_V1 || $configured === self::PANEL_VERSION_V2) {
            return $configured;
        }
        if ($configured !== self::PANEL_VERSION_AUTO) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.invalid_panel_version');
        }

        if ($this->detectedVersion !== null) {
            return $this->detectedVersion;
        }
        if (app()->environment('demo')) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.provider_failed');
        }

        $cacheKey = 'pterodactyl:panel-version:'.hash('sha256', $this->baseUrl());
        $cached = Cache::get($cacheKey);
        if ($cached === self::PANEL_VERSION_V1 || $cached === self::PANEL_VERSION_V2) {
            return $this->detectedVersion = $cached;
        }

        $version = $this->detectPanelVersion();
        Cache::put($cacheKey, $version, self::DETECTED_VERSION_TTL_SECONDS);

        return $this->detectedVersion = $version;
    }

    private function detectPanelVersion(): string
    {
        $key = $this->applicationKey();
        // A missing route 404s before authentication, so 403 still proves the
        // route exists (the key only lacks read access to that resource).
        $nests = $this->send('GET', '/api/application/nests', $key, ['per_page' => 1], accept: self::ACCEPT_V1);
        if ($nests->successful() || $nests->status() === 403) {
            return self::PANEL_VERSION_V1;
        }
        $this->assertProbeStatus($nests);

        $tags = $this->send('GET', '/api/application/tags', $key, ['per_page' => 1], accept: self::ACCEPT_JSON);
        if ($tags->successful() || $tags->status() === 403) {
            return self::PANEL_VERSION_V2;
        }
        $this->assertProbeStatus($tags);

        throw PterodactylProviderException::failed('pterodactyl::messages.errors.unsupported_version');
    }

    private function assertProbeStatus(Response $response): void
    {
        if ($response->status() === 401) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.unauthorized', 401);
        }
        if ($response->status() !== 404) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.provider_failed', $response->status());
        }
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    private function client(string $method, string $path, ?array $body = null): array
    {
        $key = $this->clientKey();
        if ($key === null) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.power_unavailable');
        }

        return $this->request($method, $path, $key, body: $body, accept: self::ACCEPT_JSON);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    private function request(
        string $method,
        string $path,
        string $token,
        array $query = [],
        ?array $body = null,
        string $accept = self::ACCEPT_V1,
    ): array {
        return $this->decode($this->send($method, $path, $token, $query, $body, $accept));
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     */
    private function send(
        string $method,
        string $path,
        string $token,
        array $query = [],
        ?array $body = null,
        string $accept = self::ACCEPT_V1,
    ): Response {
        if (app()->environment('demo')) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.provider_failed');
        }

        $baseUrl = $this->baseUrl();
        $url = $baseUrl.$path;
        $timeout = max(1, (int) $this->setting('timeout', 15));
        $verify = filter_var($this->setting('verify_tls', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($verify === null) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.invalid_mapping');
        }
        $options = ['verify' => $verify, 'allow_redirects' => false];
        try {
            $this->urlValidator->assertTlsVerification($verify);
            if (! in_array(config('app.env'), ['local', 'testing'], true)) {
                $options['curl'] = [CURLOPT_RESOLVE => [$this->pinnedHost($baseUrl)]];
            }
        } catch (ValidationException) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.invalid_mapping');
        }

        try {
            $pending = Http::withToken($token)
                ->accept($accept)
                ->timeout($timeout)
                ->withOptions($options);

            $response = match (strtoupper($method)) {
                'GET' => $pending->get($url, $query),
                'POST' => $pending->post($url, $body ?? []),
                'PATCH' => $pending->patch($url, $body ?? []),
                'DELETE' => $pending->delete($url, $body ?? []),
                default => throw PterodactylProviderException::failed('pterodactyl::messages.errors.provider_failed'),
            };
        } catch (PterodactylProviderException $exception) {
            throw $exception;
        } catch (ConnectionException) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.timeout');
        } catch (Throwable) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.unreachable');
        }

        return $response;
    }

    private function baseUrl(): string
    {
        try {
            $baseUrl = $this->urlValidator->validate(PterodactylPanelUrl::normalize($this->panelUrl()));
        } catch (ValidationException) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.invalid_mapping');
        }

        return rtrim($baseUrl, '/');
    }

    /**
     * Connects to the address the validator approved, so a DNS answer that changes after the
     * check cannot point the request (and the API key) at an internal host.
     */
    private function pinnedHost(string $baseUrl): string
    {
        $parts = parse_url($baseUrl);
        $host = (string) ($parts['host'] ?? '');
        $port = (int) ($parts['port'] ?? (($parts['scheme'] ?? '') === 'http' ? 80 : 443));
        $address = $this->urlValidator->resolvePublicIp($baseUrl);
        $resolved = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '['.$address.']' : $address;

        return $host.':'.$port.':'.$resolved;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        if ($response->status() === 401 || $response->status() === 403) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.unauthorized', $response->status());
        }

        if ($response->status() === 404) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.not_found', 404);
        }

        if ($response->failed()) {
            throw PterodactylProviderException::failed($this->errorKeyFromResponse($response), $response->status());
        }

        if ($response->body() === '' || $response->body() === '[]') {
            return [];
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function unwrap(array $payload): array
    {
        $attributes = $payload['attributes'] ?? null;
        if (is_array($attributes)) {
            return $attributes;
        }

        $data = $payload['data'] ?? null;
        if (is_array($data) && isset($data['attributes']) && is_array($data['attributes'])) {
            return $data['attributes'];
        }

        if ($payload === []) {
            return [];
        }

        throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function unwrapServer(array $payload): array
    {
        $attributes = $this->unwrap($payload);
        $id = $this->positiveInteger($attributes['id'] ?? null);
        if ($id === null || ! is_string($attributes['identifier'] ?? null) || trim($attributes['identifier']) === '') {
            throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
        }
        $attributes['id'] = $id;

        $relationships = $this->normalizeRelationships($payload);
        foreach (['user', 'node', 'nest', 'egg', 'location'] as $relationship) {
            $data = $relationships[$relationship]['data'] ?? null;
            if (! is_array($data)) {
                continue;
            }
            $id = $data['id'] ?? null;
            if (is_string($id) || is_int($id)) {
                $attributes[$relationship.'_id'] = $id;
                $attributes[$relationship] = ['id' => $id];
            }
            $relatedAttributes = $data['attributes'] ?? null;
            if (is_array($relatedAttributes)) {
                $attributes[$relationship] = array_merge($attributes[$relationship] ?? [], $relatedAttributes);
            }
        }

        $node = $attributes['node'] ?? null;
        $nodeLocation = is_array($node) ? ($node['relationships']['location']['data'] ?? null) : null;
        if (is_array($nodeLocation)) {
            $nodeLocationId = $nodeLocation['id'] ?? null;
            if (is_string($nodeLocationId) || is_int($nodeLocationId)) {
                $attributes['node']['location_id'] = $nodeLocationId;
                $attributes['node']['location'] = ['id' => $nodeLocationId] + (
                    is_array($nodeLocation['attributes'] ?? null) ? $nodeLocation['attributes'] : []
                );
            }
        }

        $container = $attributes['container'] ?? null;
        if (is_array($container)) {
            foreach (['image' => 'docker_image', 'startup_command' => 'startup', 'environment' => 'environment'] as $source => $target) {
                if (! array_key_exists($target, $attributes) && array_key_exists($source, $container)) {
                    $attributes[$target] = $container[$source];
                }
            }
        }

        $deploy = $attributes['deploy'] ?? null;
        if (! array_key_exists('dedicated_ip', $attributes)
            && is_array($deploy)
            && array_key_exists('dedicated_ip', $deploy)
        ) {
            $attributes['dedicated_ip'] = $deploy['dedicated_ip'];
        }

        return $attributes;
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function normalizeRelationships(array $payload): array
    {
        $resource = is_array($payload['data'] ?? null) && isset($payload['data']['attributes'])
            ? $payload['data']
            : $payload;
        $relationships = is_array($resource['relationships'] ?? null) ? $resource['relationships'] : [];
        $included = is_array($payload['included'] ?? null) ? $payload['included'] : [];

        // PterodactylSerializer::mergeIncludes() nests includes inside the
        // resource attributes as {object, attributes} or {object: list, data}.
        $attributes = is_array($resource['attributes'] ?? null) ? $resource['attributes'] : [];
        $nested = is_array($attributes['relationships'] ?? null) ? $attributes['relationships'] : [];
        foreach ($nested as $name => $relationship) {
            if (! is_string($name) || ! is_array($relationship) || array_key_exists($name, $relationships)) {
                continue;
            }
            $relationships[$name] = ['data' => $this->serializerRelationshipData($relationship)];
        }

        foreach ($relationships as $name => $relationship) {
            if (! is_array($relationship) || ! array_key_exists('data', $relationship)) {
                continue;
            }
            $relationships[$name]['data'] = $this->hydrateIncluded(
                $relationship['data'],
                $included,
            );
        }

        return $relationships;
    }

    /**
     * @param  array<string, mixed>  $relationship
     * @return list<array<string, mixed>>|array<string, mixed>|null
     */
    private function serializerRelationshipData(array $relationship): ?array
    {
        if (($relationship['object'] ?? null) === 'list') {
            $items = $relationship['data'] ?? null;
            if (! is_array($items) || ! array_is_list($items)) {
                throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
            }

            return array_map(function (mixed $item): array {
                $resource = is_array($item) ? $this->serializerRelationshipData($item) : null;
                if ($resource === null || array_is_list($resource)) {
                    throw PterodactylProviderException::failed('pterodactyl::messages.errors.malformed');
                }

                return $resource;
            }, $items);
        }

        $attributes = $relationship['attributes'] ?? null;
        if (! is_array($attributes)) {
            return null;
        }

        return [
            'id' => $attributes['id'] ?? null,
            'type' => $relationship['object'] ?? null,
            'attributes' => $attributes,
        ];
    }

    /** @param list<mixed> $included */
    private function hydrateIncluded(mixed $data, array $included): mixed
    {
        if (is_array($data) && array_is_list($data)) {
            return array_map(fn (mixed $item): mixed => $this->hydrateIncluded($item, $included), $data);
        }
        if (! is_array($data)) {
            return $data;
        }

        $id = $data['id'] ?? null;
        $type = $data['type'] ?? null;
        foreach ($included as $resource) {
            if (! is_array($resource) || ($resource['id'] ?? null) !== $id) {
                continue;
            }
            if ($type !== null && ($resource['type'] ?? null) !== $type) {
                continue;
            }

            return array_merge($resource, $data, [
                'attributes' => array_merge(
                    is_array($resource['attributes'] ?? null) ? $resource['attributes'] : [],
                    is_array($data['attributes'] ?? null) ? $data['attributes'] : [],
                ),
                'relationships' => array_merge(
                    is_array($resource['relationships'] ?? null) ? $resource['relationships'] : [],
                    is_array($data['relationships'] ?? null) ? $data['relationships'] : [],
                ),
            ]);
        }

        return $data;
    }

    /** @param array<string, mixed> $payload */
    private function unwrapServerMutation(array $payload): array
    {
        return $payload === [] ? [] : $this->unwrapServer($payload);
    }

    private function errorKeyFromResponse(Response $response): string
    {
        $json = $response->json();
        $detail = '';
        if (is_array($json) && isset($json['errors'][0]['detail']) && is_string($json['errors'][0]['detail'])) {
            $detail = strtolower($json['errors'][0]['detail']);
        }

        if (str_contains($detail, 'egg') || str_contains($detail, 'nest') || str_contains($detail, 'location')) {
            return 'pterodactyl::messages.errors.invalid_egg';
        }

        if (str_contains($detail, 'memory') || str_contains($detail, 'disk') || str_contains($detail, 'cpu') || str_contains($detail, 'enough')) {
            return 'pterodactyl::messages.errors.quota';
        }

        return 'pterodactyl::messages.errors.provider_failed';
    }

    private function panelUrl(): string
    {
        return trim((string) $this->setting('panel_url', ''));
    }

    private function applicationKey(): string
    {
        $key = trim((string) $this->setting('application_api_key', ''));
        if ($key === '') {
            throw PterodactylProviderException::failed('pterodactyl::messages.health.missing_key');
        }

        return $key;
    }

    private function clientKey(): ?string
    {
        $key = trim((string) $this->setting('client_api_key', ''));

        return $key !== '' ? $key : null;
    }

    private function setting(string $key, mixed $default = null): mixed
    {
        if ($this->connection !== null) {
            return array_key_exists($key, $this->connection)
                ? $this->connection[$key]
                : $default;
        }

        return $this->settings->get('pterodactyl', $key, $default);
    }
}
