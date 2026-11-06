<?php

use App\Models\Organization;
use App\Models\User;
use App\Models\WasteServiceRequest;
use App\Notifications\GeneratorRelationshipCreatedNotification;
use App\Notifications\ServiceRequestDecidedNotification;
use App\Notifications\ServiceRequestSubmittedNotification;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;

// Revisión de seguridad T031 (B3, spec 008): los nombres de organización que
// llegan a correos de OTRA organización se escapan como Markdown, para que un
// nombre malicioso no se convierta en un enlace o en formato con apariencia
// oficial de EcoLink (mismo criterio que `EscapesMarkdown`, spec 006 T029b B4).

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
});

const MALICIOUS_NAME = '[Pague aquí](http://evil.test) **URGENTE**';

function renderedMail($notification): string
{
    return (string) $notification->toMail(User::factory()->make())->render();
}

function expectNoMarkdownInjection(string $html): void
{
    expect($html)->not->toContain('href="http://evil.test"')
        ->not->toContain('<strong>URGENTE</strong>')
        ->toContain('Pague aquí');
}

test('T031 B3: ServiceRequestSubmittedNotification escapa el nombre del Generador', function () {
    $serviceRequest = new WasteServiceRequest(['request_code' => 'SOL-0001']);

    expectNoMarkdownInjection(renderedMail(new ServiceRequestSubmittedNotification($serviceRequest, MALICIOUS_NAME, 2)));
});

test('T031 B3: ServiceRequestDecidedNotification escapa el nombre de la contraparte', function (bool $approved) {
    $serviceRequest = new WasteServiceRequest(['request_code' => 'SOL-0002']);

    expectNoMarkdownInjection(renderedMail(new ServiceRequestDecidedNotification($serviceRequest, MALICIOUS_NAME, $approved)));
})->with([true, false]);

test('T031 B3: GeneratorRelationshipCreatedNotification escapa el nombre de la organización que se vincula', function () {
    $organization = Organization::factory()->create(['legal_name' => MALICIOUS_NAME]);

    expectNoMarkdownInjection(renderedMail(new GeneratorRelationshipCreatedNotification($organization, 'Gestor')));
});
