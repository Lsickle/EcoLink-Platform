<?php

use App\Services\TaxIdNormalizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Normaliza la identificación de las organizaciones existentes (spec
// 002-normalizacion-nit, RN-002) con la misma regla que el alta y la carga
// masiva. A diferencia de `backfill_wastes_code`, aquí NO se repite la regla:
// es demasiado detallada (formato por tipo, dígito de verificación) para
// mantener dos copias, y la migración corre una sola vez.
//
// Decisiones del usuario (2026-11-03):
// - no se valida el dígito de verificación ya guardado;
// - si dos organizaciones activas del mismo tipo quedarían con el mismo
//   valor, o algún valor no se puede normalizar, NO se aplica nada y se
//   listan los casos para que alguien decida;
// - la organización Plataforma no se toca.
//
// Los mensajes de error llevan solo ids (hallazgo E, especialista-seguridad,
// 2026-11-03): quedan en los logs de despliegue, y una razón social con su
// cédula son datos personales (Ley 1581). El detalle se consulta en la base.
// Un tipo fuera del catálogo también se reporta (hallazgo G).
//
// Las eliminadas (soft delete) se normalizan si se puede, pero no cuentan
// para los choques, igual que el índice único parcial (`WHERE deleted_at IS
// NULL`). `down()` no deshace nada: el formato original no se puede
// reconstruir.
return new class extends Migration
{
    public function up(): void
    {
        $organizations = DB::table('organizations')
            ->where('is_platform_tenant', false)
            ->orderBy('id')
            ->get(['id', 'tax_id', 'tax_id_type', 'deleted_at']);

        $updates = [];
        $problems = [];
        $seen = [];

        foreach ($organizations as $organization) {
            $isActive = $organization->deleted_at === null;
            $normalized = in_array($organization->tax_id_type, TaxIdNormalizer::TYPES, true)
                ? TaxIdNormalizer::normalize($organization->tax_id_type, $organization->tax_id, verifyCheckDigit: false)
                : null;

            if ($normalized === null) {
                if ($isActive) {
                    $problems[] = "#{$organization->id}: la identificación no se puede normalizar para su tipo.";
                }

                continue;
            }

            if ($isActive) {
                $key = $organization->tax_id_type.'|'.$normalized;

                if (isset($seen[$key])) {
                    $problems[] = "#{$organization->id} choca con #{$seen[$key]->id}: misma identificación normalizada, tipo {$organization->tax_id_type}.";
                } else {
                    $seen[$key] = $organization;
                }
            }

            if ($normalized !== $organization->tax_id) {
                $updates[$organization->id] = $normalized;
            }
        }

        if ($problems !== []) {
            throw new RuntimeException("No se normalizó ninguna identificación. Resuelve estos casos y vuelve a migrar:\n".implode("\n", $problems));
        }

        DB::transaction(function () use ($updates) {
            foreach ($updates as $id => $taxId) {
                DB::table('organizations')->where('id', $id)->update(['tax_id' => $taxId]);
            }
        });
    }

    public function down(): void
    {
        //
    }
};
