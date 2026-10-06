<?php

use App\Models\ScheduledTaskExecution;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

if (! is_dir('.phpunit.cache/cache')) {
    mkdir('.phpunit.cache/cache', 0755, true);
}

test('probe which artisan call drops in-memory tables', function () {
    expect(Schema::hasTable('instance_settings'))->toBeTrue('baseline after RefreshDatabase');
    ScheduledTaskExecution::create(['scheduled_task_id' => 1, 'status' => 'success']);

    Artisan::call('optimize:clear');
    expect(Schema::hasTable('instance_settings'))->toBeTrue('after optimize:clear');

    Artisan::call('config:cache');
    expect(Schema::hasTable('instance_settings'))->toBeTrue('after config:cache');

    Artisan::call('route:cache');
    expect(Schema::hasTable('instance_settings'))->toBeTrue('after route:cache');

    Artisan::call('event:cache');
    expect(Schema::hasTable('instance_settings'))->toBeTrue('after event:cache');

    expect(ScheduledTaskExecution::count())->toBe(1, 'row survived');
});
