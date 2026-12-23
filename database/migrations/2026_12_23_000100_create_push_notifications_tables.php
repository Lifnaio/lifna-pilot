<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // Encrypted, because anyone holding all three could send to the device. The hash is what a browser is found by.
            $table->text('endpoint');
            $table->char('endpoint_hash', 64)->unique();
            $table->text('public_key');
            $table->text('auth_token');
            // Which VAPID key it was made for: a push service refuses any other.
            $table->char('vapid_key', 16);
            $table->timestamp('stopped_at')->nullable();
            $table->string('stopped_because', 20)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        // What each device was last told about a task, so nothing is sent twice and a failed send can be tried again.
        Schema::create('push_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('push_device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->string('key');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('retry_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['push_device_id', 'task_id']);
            $table->index(['sent_at', 'retry_at']);
        });

        Schema::create('notification_badges', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->char('stream', 26);
            $table->unsignedBigInteger('version')->default(1);
            $table->unsignedInteger('count')->default(0);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            // On by default because they do nothing until the person turns push on for a device.
            $table->boolean('push_when_needed')->default(true)->after('email_failures');
            $table->boolean('push_review_requests')->default(true)->after('push_when_needed');
            $table->boolean('push_testing_requests')->default(true)->after('push_review_requests');
            $table->boolean('push_failures')->default(true)->after('push_testing_requests');
            $table->boolean('push_task_names')->default(false)->after('push_failures');
            $table->boolean('app_badge')->default(true)->after('push_task_names');
        });

        Schema::table('organisation_user', function (Blueprint $table) {
            $table->boolean('push_muted')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('organisation_user', fn (Blueprint $table) => $table->dropColumn('push_muted'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['push_when_needed', 'push_review_requests', 'push_testing_requests', 'push_failures', 'push_task_names', 'app_badge']));
        Schema::dropIfExists('notification_badges');
        Schema::dropIfExists('push_deliveries');
        Schema::dropIfExists('push_devices');
    }
};
