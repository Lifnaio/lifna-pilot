<?php

use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Services\AuditLogger;

test('audit events cannot be updated', function () {
    $event = app(AuditLogger::class)->record(Organisation::factory()->create(), null, 'test.event');

    $event->update(['action' => 'tampered']);
})->throws(LogicException::class, 'immutable');

test('audit events cannot be deleted through the model', function () {
    $event = app(AuditLogger::class)->record(Organisation::factory()->create(), null, 'test.event');

    $event->delete();
})->throws(LogicException::class, 'immutable');

test('audit events record their subject', function () {
    $organisation = Organisation::factory()->create();

    $event = app(AuditLogger::class)->record($organisation, null, 'test.event', $organisation, ['k' => 'v']);

    expect(AuditEvent::find($event->id)->subject->is($organisation))->toBeTrue()
        ->and($event->metadata)->toBe(['k' => 'v']);
});
