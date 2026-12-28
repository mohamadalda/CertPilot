<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->text('value')->nullable();
        });
        Schema::create('credentials', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('type', 16);
            $t->string('username');
            $t->text('secret');
            $t->timestamps();
        });
        Schema::create('servers', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('host');
            $t->unsignedSmallInteger('port');
            $t->string('os', 16);
            $t->foreignId('credential_id')->constrained()->restrictOnDelete();
            $t->string('verify_mode', 16)->default('executor');
            $t->string('winrm_transport', 16)->default('ntlm');
            $t->text('host_key')->nullable();
            $t->string('host_key_fingerprint')->nullable();
            $t->string('helper_version', 16)->nullable();
            $t->json('helper_templates')->nullable();
            $t->boolean('helper_ready')->default(false);
            $t->timestamp('checked_at')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamp('detected_at')->nullable();
            $t->json('detection')->nullable();
            $t->timestamps();
            $t->unique(['host', 'port']);
        });
        Schema::create('server_groups', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('description')->nullable();
            $t->timestamps();
        });
        Schema::create('server_server_group', function (Blueprint $t) {
            $t->foreignId('server_group_id')->constrained()->cascadeOnDelete();
            $t->foreignId('server_id')->constrained()->cascadeOnDelete();
            $t->primary(['server_group_id', 'server_id']);
        });
        Schema::create('certificates', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('common_name');
            $t->string('issuer');
            $t->json('sans');
            $t->string('serial');
            $t->string('key_type');
            $t->string('fingerprint', 64)->unique();
            $t->timestamp('not_before')->nullable();
            $t->timestamp('not_after')->nullable()->index();
            $t->json('warnings');
            $t->text('cert');
            $t->text('chain');
            $t->text('private_key');
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('services', function (Blueprint $t) {
            $t->id();
            $t->foreignId('server_id')->constrained()->cascadeOnDelete();
            $t->string('key');
            $t->string('adapter', 32);
            $t->string('name');
            $t->string('version')->nullable();
            $t->string('container')->nullable();
            $t->string('image')->nullable();
            $t->string('compose_project')->nullable();
            $t->text('test_command')->nullable();
            $t->text('reload_command')->nullable();
            $t->json('notes');
            $t->json('sites');
            $t->timestamps();
            $t->unique(['server_id', 'key']);
        });
        Schema::create('deployments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('certificate_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('type', 16)->default('deploy');
            $t->boolean('dry_run')->default(false);
            $t->string('status', 16)->default('draft')->index();
            $t->string('plan_hash', 64)->nullable();
            $t->timestamp('scheduled_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->string('ai_status', 16)->nullable();
            $t->json('ai_explanation')->nullable();
            $t->timestamps();
        });
        Schema::create('deployment_targets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('deployment_id')->constrained()->cascadeOnDelete();
            $t->foreignId('server_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('position');
            $t->string('status', 16)->default('pending')->index();
            $t->json('plan');
            $t->string('txn_id', 64)->unique();
            $t->boolean('needs_reconcile')->default(false);
            $t->unsignedSmallInteger('reconcile_attempts')->default(0);
            $t->text('error')->nullable();
            $t->text('diagnostics')->nullable();
            $t->string('ai_status', 16)->nullable();
            $t->json('ai_diagnosis')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });
        Schema::create('deployment_steps', function (Blueprint $t) {
            $t->id();
            $t->foreignId('deployment_target_id')->constrained()->cascadeOnDelete();
            $t->string('step', 32);
            $t->string('status', 16);
            $t->text('message')->nullable();
            $t->timestamp('at', 3)->nullable();
        });
        Schema::create('backups', function (Blueprint $t) {
            $t->id();
            $t->foreignId('deployment_target_id')->constrained()->cascadeOnDelete();
            $t->foreignId('server_id')->constrained()->cascadeOnDelete();
            $t->string('txn_id', 64);
            $t->string('path');
            $t->json('previous');
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('templates', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 40)->unique();
            $t->string('name');
            $t->string('os', 16);
            $t->json('files');
            $t->text('test_command');
            $t->text('reload_command');
            $t->unsignedSmallInteger('port')->default(443);
            $t->json('domains');
            $t->text('notes')->nullable();
            $t->string('source', 16)->default('admin');
            $t->string('status', 16)->default('draft');
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
        });
        Schema::create('endpoints', function (Blueprint $t) {
            $t->id();
            $t->string('domain');
            $t->string('host');
            $t->unsignedSmallInteger('port')->default(443);
            $t->foreignId('server_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('source', 16)->default('manual');
            $t->string('status', 16)->default('unknown');
            $t->text('error')->nullable();
            $t->string('fingerprint', 64)->nullable();
            $t->string('common_name')->nullable();
            $t->timestamp('not_after')->nullable()->index();
            $t->timestamp('checked_at')->nullable();
            $t->timestamps();
            $t->unique(['domain', 'host', 'port']);
        });
        Schema::create('sent_reminders', function (Blueprint $t) {
            $t->id();
            $t->string('fingerprint', 64);
            $t->unsignedSmallInteger('threshold');
            $t->string('channel', 16);
            $t->timestamp('sent_at');
            $t->unique(['fingerprint', 'threshold', 'channel']);
        });
        Schema::create('ai_requests', function (Blueprint $t) {
            $t->id();
            $t->string('purpose', 32);
            $t->string('driver', 16);
            $t->string('model');
            $t->longText('payload');
            $t->longText('response')->nullable();
            $t->boolean('ok')->default(false);
            $t->text('error')->nullable();
            $t->unsignedInteger('duration_ms')->default(0);
            $t->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('actor')->nullable();
            $t->string('action', 64)->index();
            $t->string('subject')->nullable();
            $t->json('meta')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        foreach (['audit_logs', 'ai_requests', 'sent_reminders', 'endpoints', 'templates', 'backups', 'deployment_steps',
            'deployment_targets', 'deployments', 'services', 'certificates', 'server_server_group', 'server_groups',
            'servers', 'credentials', 'settings'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
