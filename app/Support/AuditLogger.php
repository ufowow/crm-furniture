<?php

namespace App\Support;

use App\Models\AuditLog;
use Illuminate\Contracts\Auth\Factory as AuthFactory;

class AuditLogger
{
    public function __construct(
        protected TenantContext $context,
        protected AuthFactory $auth,
    ) {}

    /**
     * Write an entry to the audit log (spec §5 rule 7) for the current tenant and user.
     */
    public function log(string $action, string $entity, ?int $entityId = null, ?array $diff = null): AuditLog
    {
        return AuditLog::create([
            'tenant_id' => $this->context->tenantId(),
            'user_id' => $this->auth->id(),
            'action' => $action,
            'entity' => $entity,
            'entity_id' => $entityId,
            'diff' => $diff,
        ]);
    }
}
