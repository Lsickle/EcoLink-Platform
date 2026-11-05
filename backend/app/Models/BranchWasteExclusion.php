<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\BranchWasteExclusionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// esquema-bd: branch_waste_exclusions (spec 005, data-model.md). Una fila =
// el residuo NO se genera en esa sede; su ausencia = aplica (FR-001). Sin
// soft delete: volver a incluir borra la fila y el historial queda en
// `security_logs` (research R3). `created_by` se fija server-side
// (BranchWasteController), nunca desde el cliente.
#[Fillable([
    'tenant_organization_id', 'organization_id', 'branch_id', 'waste_id', 'created_by',
])]
class BranchWasteExclusion extends Model
{
    /** @use HasFactory<BranchWasteExclusionFactory> */
    use HasFactory, HasUuid;

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function waste(): BelongsTo
    {
        return $this->belongsTo(Waste::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
