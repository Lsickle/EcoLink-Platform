<?php

use App\Events\WeightDistributionPending;
use App\Listeners\NotifyWeightDistributionPending;
use App\Models\WeightDistribution;
use App\Notifications\WeightDistributionPendingNotification;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (US4, T038; research R9, contracts §8, FR-020b): aviso a la
// transportadora Subgestor cuando un descargue queda "Por distribuir".

beforeEach(function () {
    $this->s = WeightDistributionScenario::make($this);
});

function wd20nEvaluate($test, $reception = null): ?WeightDistribution
{
    return app(WeightDistributionReadiness::class)->evaluate($reception ?? $test->s->reception, $test->s->subgestorLogistics)['distribution'];
}

test('spec 020 R9 FR-020b: el evento se despacha después del commit, una vez y solo en modo SUBGESTOR', function () {
    Event::fake([WeightDistributionPending::class]);

    $distribution = wd20nEvaluate($this);
    wd20nEvaluate($this);
    wd20nEvaluate($this, $this->s->plainCarrierReception());
    wd20nEvaluate($this, $this->s->selfTransportReception());

    Event::assertDispatchedTimes(WeightDistributionPending::class, 1);
    Event::assertDispatched(WeightDistributionPending::class, fn (WeightDistributionPending $event) => $event->distributionId === $distribution->id
        && $event->organizationId === $this->s->subgestor->id
        && $event->permission === 'weight_distributions.manage');

    expect(new WeightDistributionPending(1, 2, 'weight_distributions.manage'))->toBeInstanceOf(ShouldDispatchAfterCommit::class);
});

test('spec 020 R9: el listener avisa a quienes tienen weight_distributions.manage en la transportadora, no a generadores ni a la receptora', function () {
    Notification::fake();
    $generatorUser = actorWithSeededRoles(['LOGÍSTICA'], $this->s->generators[1]->id);

    $distribution = wd20nEvaluate($this);

    foreach ([$this->s->subgestorAdmin, $this->s->subgestorLogistics, $this->s->subgestorOperations] as $user) {
        Notification::assertSentTo($user, WeightDistributionPendingNotification::class, fn ($notification) => $notification->details['uuid'] === $distribution->uuid);
    }

    foreach ([$this->s->subgestorDriver, $this->s->receiverLogistics, $this->s->receiverAdmin, $generatorUser, $this->s->staff] as $user) {
        Notification::assertNotSentTo($user, WeightDistributionPendingNotification::class);
    }

    expect(new NotifyWeightDistributionPending)->toBeInstanceOf(ShouldQueue::class);
});

test('spec 020 contracts §8: contenido del correo con ruta, planta, fecha, total y enlace; escapa el Markdown', function () {
    Notification::fake();
    $this->s->plant->forceFill(['name' => 'Planta [Mala](http://x.test) *uno*'])->save();

    $distribution = wd20nEvaluate($this);

    Notification::assertSentTo($this->s->subgestorLogistics, WeightDistributionPendingNotification::class, function ($notification) use ($distribution) {
        /** @var MailMessage $mail */
        $mail = $notification->toMail($this->s->subgestorLogistics);
        $rendered = mailText((string) $mail->render());

        expect($notification)->toBeInstanceOf(ShouldQueue::class)
            ->and($notification->afterCommit)->toBeTrue()
            ->and($mail->subject)->toStartWith('Tienes un descargue por distribuir')
            ->and($rendered)->toContain($this->s->reception->route->route_code)
            ->and($rendered)->toContain('Planta [Mala](http://x.test) *uno*')
            ->and($rendered)->not->toContain('href="http://x.test"')
            ->and($rendered)->toContain('131,3 kg')
            ->and($mail->actionUrl)->toEndWith("/admin/weight-distributions/{$distribution->uuid}");

        return true;
    });
});

test('spec 020 FR-020b: un fallo del correo no revierte la distribución', function () {
    Notification::shouldReceive('send')->andThrow(new RuntimeException('SMTP caído'));
    Notification::shouldReceive('route')->andThrow(new RuntimeException('SMTP caído'));

    $distribution = wd20nEvaluate($this);

    expect($distribution)->not->toBeNull()
        ->and(WeightDistribution::query()->whereKey($distribution->id)->exists())->toBeTrue();
});
