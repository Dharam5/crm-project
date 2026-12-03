<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'password_changed_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('password_changed_at')->nullable()->after('password');
            });
        }

        if (!Schema::hasColumn('users', 'failed_login_count')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedTinyInteger('failed_login_count')->default(0);
            });
        }

        if (!Schema::hasColumn('users', 'locked_until')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('locked_until')->nullable();
            });
        }

        if (!Schema::hasColumn('users', 'notification_prefs')) {
            Schema::table('users', function (Blueprint $table) {
                $table->json('notification_prefs')->nullable();
            });
        }

        if (!Schema::hasTable('login_attempts')) {
            Schema::create('login_attempts', function (Blueprint $table) {
                $table->id();
                $table->string('email');
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent')->nullable();
                $table->boolean('success')->default(false);
                $table->timestamp('attempted_at');
                $table->index(['email', 'attempted_at'], 'login_attempts_email_time_idx');
                $table->index(['ip_address', 'attempted_at'], 'login_attempts_ip_time_idx');
            });
        }

        if (!Schema::hasTable('email_notification_log')) {
            Schema::create('email_notification_log', function (Blueprint $table) {
                $table->id();
                $table->foreignId('org_id')->nullable()->constrained('organizations')->nullOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
                $table->string('type');
                $table->string('recipient_email');
                $table->string('subject');
                $table->string('status')->default('sent');
                $table->text('error')->nullable();
                $table->timestamps();
                $table->index(['org_id', 'type', 'created_at'], 'email_log_org_type_time_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('email_notification_log');
        Schema::dropIfExists('login_attempts');

        foreach (['notification_prefs', 'locked_until', 'failed_login_count', 'password_changed_at'] as $column) {
            if (Schema::hasColumn('users', $column)) {
                Schema::table('users', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
