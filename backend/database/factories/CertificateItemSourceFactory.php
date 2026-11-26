<?php

namespace Database\Factories;

use App\Models\CertificateItem;
use App\Models\CertificateItemSource;
use App\Models\WasteServiceRequestItem;
use App\Models\WeightDistributionLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 021 (T006): línea de distribución que suma un residuo del certificado.
 *
 * @extends Factory<CertificateItemSource>
 */
class CertificateItemSourceFactory extends Factory
{
    protected $model = CertificateItemSource::class;

    public function definition(): array
    {
        return [
            'certificate_item_id' => CertificateItem::factory(),
            'weight_distribution_line_id' => WeightDistributionLine::factory(),
            'waste_service_request_item_id' => WasteServiceRequestItem::factory(),
            'quantity_kg' => '10.000',
        ];
    }
}
