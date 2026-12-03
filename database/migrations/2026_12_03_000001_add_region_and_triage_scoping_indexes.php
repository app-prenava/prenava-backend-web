<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('user_profile') && Schema::hasColumn('user_profile', 'regency_code') && ! Schema::hasIndex('user_profile', 'idx_user_profile_region')) {
            Schema::table('user_profile', function (Blueprint $table) {
                $table->index(['regency_code', 'district_code'], 'idx_user_profile_region');
            });
        }

        if (Schema::hasTable('bidan_profile') && Schema::hasColumn('bidan_profile', 'regency_code') && ! Schema::hasIndex('bidan_profile', 'idx_bidan_profile_region_verified')) {
            Schema::table('bidan_profile', function (Blueprint $table) {
                $table->index(['regency_code', 'district_code', 'is_verified_partner'], 'idx_bidan_profile_region_verified');
            });
        }

        if (Schema::hasTable('appointments') && ! Schema::hasIndex('appointments', 'idx_appointments_bidan_user')) {
            Schema::table('appointments', function (Blueprint $table) {
                $table->index(['bidan_id', 'user_id', 'status'], 'idx_appointments_bidan_user');
            });
        }

        if (Schema::hasTable('maternal_triage_scores') && ! Schema::hasIndex('maternal_triage_scores', 'idx_triage_user_calc')) {
            Schema::table('maternal_triage_scores', function (Blueprint $table) {
                $table->index(['user_id', 'calculated_at'], 'idx_triage_user_calc');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('bidan_profile') && Schema::hasIndex('bidan_profile', 'idx_bidan_profile_region_verified')) {
            Schema::table('bidan_profile', function (Blueprint $table) {
                $table->dropIndex('idx_bidan_profile_region_verified');
            });
        }

        if (Schema::hasTable('appointments') && Schema::hasIndex('appointments', 'idx_appointments_bidan_user')) {
            Schema::table('appointments', function (Blueprint $table) {
                $table->dropIndex('idx_appointments_bidan_user');
            });
        }

        if (Schema::hasTable('maternal_triage_scores') && Schema::hasIndex('maternal_triage_scores', 'idx_triage_user_calc')) {
            Schema::table('maternal_triage_scores', function (Blueprint $table) {
                $table->dropIndex('idx_triage_user_calc');
            });
        }
    }
};
