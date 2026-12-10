<?php

declare(strict_types=1);

namespace App\Infrastructure\Tools;

/**
 * Enforces Home Assistant read/write allowlists and non-overridable PHP hard blocks
 * for critical domains: lock.*, alarm_control_panel.*, shell_command.* and gates in cover.*.
 */
final readonly class HomeAssistantPolicy
{
    public const ENTITY_PATTERN = '/^[a-z0-9_]+\.[a-z0-9_]+$/';
    public const IDENTIFIER_PATTERN = '/^[a-z0-9_]+$/';

    /** @var list<string> */
    public const HARD_BLOCKED_DOMAINS = [
        'lock',
        'alarm_control_panel',
        'shell_command',
    ];

    /** @var list<string> */
    public const HARD_BLOCKED_SERVICES = [
        'scene.create',
        'scene.apply',
        'scene.reload',
    ];

    /** @var list<string> */
    public const GATE_COVER_FRAGMENTS = [
        'gate',
        'garage',
        'brama',
        'garaz',
        'wjazd',
        'furtk',
    ];

    /**
     * @param list<string> $readEntities
     * @param list<string> $writeServices
     * @param list<string> $writeEntities
     */
    public function __construct(
        private array $readEntities = [],
        private array $writeServices = [],
        private array $writeEntities = [],
    ) {
    }

    public function isHardBlockedEntity(string $entityId): bool
    {
        $normalized = strtolower(trim($entityId));
        if (!str_contains($normalized, '.')) {
            return false;
        }
        [$domain, $objectId] = explode('.', $normalized, 2);
        if (in_array($domain, self::HARD_BLOCKED_DOMAINS, true)) {
            return true;
        }
        if ($domain === 'cover') {
            foreach (self::GATE_COVER_FRAGMENTS as $fragment) {
                if (str_contains($objectId, $fragment)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function isHardBlockedDomain(string $domain): bool
    {
        return in_array(strtolower(trim($domain)), self::HARD_BLOCKED_DOMAINS, true);
    }

    /**
     * @return array{allowed: bool, error: string|null, message: string|null}
     */
    public function checkRead(string $entityId): array
    {
        $normalized = strtolower(trim($entityId));
        if (!preg_match(self::ENTITY_PATTERN, $normalized)) {
            return [
                'allowed' => false,
                'error' => 'invalid_entity_id',
                'message' => 'Nieprawidłowy identyfikator encji Home Assistant.',
            ];
        }

        if ($this->isHardBlockedEntity($normalized)) {
            return [
                'allowed' => false,
                'error' => 'blocked_critical_domain',
                'message' => 'Dostęp do krytycznej domeny Home Assistant jest twardo zablokowany w kodzie.',
            ];
        }

        if (!$this->matchesAllowlist($normalized, $this->readEntities)) {
            return [
                'allowed' => false,
                'error' => 'not_in_allowlist',
                'message' => 'Ta encja nie znajduje się na białej liście odczytu (ha.read_entities).',
            ];
        }

        return ['allowed' => true, 'error' => null, 'message' => null];
    }

    /**
     * @return array{allowed: bool, error: string|null, message: string|null}
     */
    public function checkWrite(string $domain, string $service, string $entityId): array
    {
        $normDomain = strtolower(trim($domain));
        $normService = strtolower(trim($service));
        $normEntity = strtolower(trim($entityId));

        if (!preg_match(self::IDENTIFIER_PATTERN, $normDomain) || !preg_match(self::IDENTIFIER_PATTERN, $normService)) {
            return [
                'allowed' => false,
                'error' => 'invalid_service',
                'message' => 'Nieprawidłowa nazwa domeny lub usługi Home Assistant.',
            ];
        }

        if (!preg_match(self::ENTITY_PATTERN, $normEntity)) {
            return [
                'allowed' => false,
                'error' => 'invalid_entity_id',
                'message' => 'Nieprawidłowy identyfikator encji Home Assistant.',
            ];
        }

        if ($this->isHardBlockedDomain($normDomain) || $this->isHardBlockedEntity($normEntity)) {
            return [
                'allowed' => false,
                'error' => 'blocked_critical_domain',
                'message' => 'Sterowanie domenami krytycznymi (zamki, alarmy, shell_command, bramy) jest twardo zablokowane w kodzie PHP.',
            ];
        }

        $serviceFull = $normDomain.'.'.$normService;
        if (in_array($serviceFull, self::HARD_BLOCKED_SERVICES, true)) {
            return [
                'allowed' => false,
                'error' => 'blocked_critical_domain',
                'message' => 'Tworzenie i modyfikowanie scen Home Assistant (scene.create, scene.apply, scene.reload) jest twardo zablokowane w kodzie PHP.',
            ];
        }

        if (!$this->matchesAllowlist($serviceFull, $this->writeServices)) {
            return [
                'allowed' => false,
                'error' => 'not_in_allowlist',
                'message' => 'Ta usługa nie znajduje się na białej liście zapisu (ha.write_services).',
            ];
        }

        if ($normDomain === 'scene' || str_starts_with($normEntity, 'scene.')) {
            if (!$this->matchesExactAllowlist($normEntity, $this->writeEntities)) {
                return [
                    'allowed' => false,
                    'error' => 'entity_not_in_allowlist',
                    'message' => 'Dla scen wymagana jest dokładna nazwa na białej liście zapisu (ha.write_entities) — wzorzec scene.* jest zabroniony.',
                ];
            }

            return ['allowed' => true, 'error' => null, 'message' => null];
        }

        if ($this->writeEntities !== [] && !$this->matchesAllowlist($normEntity, $this->writeEntities)) {
            return [
                'allowed' => false,
                'error' => 'entity_not_in_allowlist',
                'message' => 'Ta encja nie znajduje się na białej liście sterowania (ha.write_entities).',
            ];
        }

        return ['allowed' => true, 'error' => null, 'message' => null];
    }

    /**
     * Exact-only allowlist matcher (wildcards like scene.* are explicitly ignored).
     *
     * @param list<string> $allowlist
     */
    private function matchesExactAllowlist(string $value, array $allowlist): bool
    {
        foreach ($allowlist as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            $trimmed = strtolower(trim($entry));
            if ($trimmed === '' || str_contains($trimmed, '*') || str_contains($trimmed, '?')) {
                continue;
            }
            if ($trimmed === $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $allowlist
     */
    private function matchesAllowlist(string $value, array $allowlist): bool
    {
        foreach ($allowlist as $pattern) {
            if (!is_string($pattern)) {
                continue;
            }
            $trimmed = strtolower(trim($pattern));
            if ($trimmed === '') {
                continue;
            }
            if (fnmatch($trimmed, $value)) {
                return true;
            }
        }

        return false;
    }
}
