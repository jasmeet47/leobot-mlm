<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '2s'");
            DB::statement("SET LOCAL statement_timeout = '20s'");
        }
        Schema::create('identity_controls', function (Blueprint $t): void {
            $t->id();
            foreach (['common_registration', 'sso', 'lumiflowon_registration', 'playdex_registration', 'playdex_points', 'inventory_approved'] as $flag) {
                $t->boolean($flag)->default(false);
            }
            $t->timestamps();
        });
        DB::table('identity_controls')->insert(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('identity_members', function (Blueprint $t): void {
            $t->uuid('subject')->primary();
            $t->foreignId('user_id')->unique()->constrained('users')->restrictOnDelete();
            $t->string('public_member_id')->unique();
            $t->string('normalized_email')->nullable()->unique();
            $t->string('verified_mobile', 16)->nullable()->unique();
            $t->timestampTz('mobile_verified_at')->nullable();
            $t->string('identity_status', 16)->default('pending');
            $t->unsignedBigInteger('profile_version')->default(0);
            $t->unsignedBigInteger('authorization_version')->default(0);
            $t->unsignedBigInteger('genealogy_version')->default(0);
            $t->timestamps();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE identity_members ADD CONSTRAINT identity_mobile_proof_consistency CHECK ((verified_mobile IS NULL AND mobile_verified_at IS NULL) OR (verified_mobile ~ '^\\+[1-9][0-9]{6,14}$' AND mobile_verified_at IS NOT NULL))");
            DB::statement("ALTER TABLE identity_members ADD CONSTRAINT identity_status_valid CHECK (identity_status IN ('pending','active','suspended','retired'))");
        }
        Schema::create('identity_entitlements', function (Blueprint $t): void {
            $t->id();
            $t->foreignUuid('subject')->constrained('identity_members', 'subject')->restrictOnDelete();
            $t->string('product', 24);
            $t->boolean('enabled')->default(false);
            $t->timestampTz('suspended_at')->nullable();
            $t->unsignedBigInteger('version')->default(0);
            $t->timestamps();
            $t->unique(['subject', 'product']);
        });
        Schema::create('identity_link_reviews', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->uuid('request_key')->unique();
            $t->string('product', 24);
            $t->unsignedBigInteger('external_local_id');
            $t->foreignUuid('subject')->constrained('identity_members', 'subject')->restrictOnDelete();
            $t->string('status', 16)->default('pending');
            $t->char('proof_digest', 64);
            $t->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestampTz('expires_at');
            $t->timestampTz('reviewed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('identity_outbox', function (Blueprint $t): void {
            $t->uuid('event_id')->primary();
            $t->foreignUuid('subject')->constrained('identity_members', 'subject')->restrictOnDelete();
            $t->unsignedBigInteger('version');
            $t->string('event_type', 60);
            $t->json('payload');
            $t->timestampTz('created_at');
            $t->unique(['subject', 'version']);
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '2s'");
            DB::statement("SET LOCAL statement_timeout = '20s'");
        }
        // Operational rollback keeps mappings/evidence; never erase identity history through migrate:rollback.
        foreach (['identity_outbox', 'identity_link_reviews', 'identity_entitlements', 'identity_members'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Identity data exists: disable integration and retain additive tables. Destructive rollback refused.');
            }
        }
        foreach (['identity_outbox', 'identity_link_reviews', 'identity_entitlements', 'identity_members', 'identity_controls'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
