<?php

declare(strict_types=1);

namespace SDS\Services;

/**
 * Global hazard rules (2026-12-22, migration 078): the rules cannot be used,
 * so finished-good SDS generation stops (fail closed) instead of publishing
 * sheets that silently lose a rule's hazard. Thrown by
 * GlobalHazardRuleStore::activeRules() when the rules table exists but cannot
 * be read, or when an ACTIVE rule is invalid (its classification is no longer
 * allowed / known, or a JSON column cannot be read). The message names the
 * rule and tells the operator to fix or deactivate it.
 */
final class GlobalHazardRuleException extends \RuntimeException
{
}
