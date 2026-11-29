<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('company_groups')) {
            Schema::table('company_groups', function (Blueprint $table) {
                if (!Schema::hasColumn('company_groups', 'owner_user_id')) {
                    $table->unsignedInteger('owner_user_id')->nullable()->after('id')->index();
                }
                if (!Schema::hasColumn('company_groups', 'primary_contact_name')) {
                    $table->string('primary_contact_name', 150)->nullable()->after('status');
                }
                if (!Schema::hasColumn('company_groups', 'primary_contact_email')) {
                    $table->string('primary_contact_email', 255)->nullable()->after('primary_contact_name');
                }
                if (!Schema::hasColumn('company_groups', 'primary_contact_phone')) {
                    $table->string('primary_contact_phone', 50)->nullable()->after('primary_contact_email');
                }
                if (!Schema::hasColumn('company_groups', 'billing_gstin')) {
                    $table->string('billing_gstin', 30)->nullable()->after('primary_contact_phone');
                }
            });
        }

        if (Schema::hasTable('companies') && !Schema::hasColumn('companies', 'owner_user_id')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->unsignedInteger('owner_user_id')->nullable()->after('company_group_id')->index();
            });
        }

        if (Schema::hasTable('saas_plans')) {
            Schema::table('saas_plans', function (Blueprint $table) {
                if (!Schema::hasColumn('saas_plans', 'allowed_verticals_json')) {
                    $table->json('allowed_verticals_json')->nullable()->after('modules_json');
                }
                if (!Schema::hasColumn('saas_plans', 'seat_limits_json')) {
                    $table->json('seat_limits_json')->nullable()->after('allowed_verticals_json');
                }
            });
        }

        if (Schema::hasTable('company_licenses')) {
            Schema::table('company_licenses', function (Blueprint $table) {
                if (!Schema::hasColumn('company_licenses', 'allowed_verticals_json')) {
                    $table->json('allowed_verticals_json')->nullable()->after('ai_read_only');
                }
                if (!Schema::hasColumn('company_licenses', 'seat_limits_json')) {
                    $table->json('seat_limits_json')->nullable()->after('allowed_verticals_json');
                }
                if (!Schema::hasColumn('company_licenses', 'entitlement_version')) {
                    $table->unsignedBigInteger('entitlement_version')->default(1)->after('seat_limits_json');
                }
            });
        }

        if (Schema::hasTable('company_branches')) {
            Schema::table('company_branches', function (Blueprint $table) {
                if (!Schema::hasColumn('company_branches', 'vertical_profile_key')) {
                    $table->string('vertical_profile_key', 50)->nullable()->after('branch_type');
                }
                if (!Schema::hasColumn('company_branches', 'vertical_subtype')) {
                    $table->string('vertical_subtype', 50)->nullable()->after('vertical_profile_key');
                }
                if (!Schema::hasColumn('company_branches', 'access_mode')) {
                    $table->string('access_mode', 20)->default('active')->after('is_active');
                }
                if (!Schema::hasColumn('company_branches', 'max_users')) {
                    $table->unsignedInteger('max_users')->nullable()->after('access_mode');
                }
                if (!Schema::hasColumn('company_branches', 'max_warehouses')) {
                    $table->unsignedInteger('max_warehouses')->nullable()->after('max_users');
                }
                if (!Schema::hasColumn('company_branches', 'suspended_at')) {
                    $table->timestamp('suspended_at')->nullable()->after('max_warehouses');
                }
                if (!Schema::hasColumn('company_branches', 'suspension_reason')) {
                    $table->string('suspension_reason', 500)->nullable()->after('suspended_at');
                }
            });
        }

        if (!Schema::hasTable('company_branch_capabilities')) {
            Schema::create('company_branch_capabilities', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('branch_id');
                $table->string('capability_key', 100);
                $table->string('mode', 16)->default('disable'); // enable | disable
                $table->unsignedInteger('updated_by')->nullable();
                $table->timestamps();

                $table->unique(['branch_id', 'capability_key'], 'cbc_branch_cap_unique');
                $table->index(['company_id', 'branch_id'], 'cbc_company_branch_idx');
            });
        }

        if (Schema::hasTable('company_user')) {
            Schema::table('company_user', function (Blueprint $table) {
                if (!Schema::hasColumn('company_user', 'is_active')) {
                    $table->boolean('is_active')->default(true)->after('role_id_override');
                }
                if (!Schema::hasColumn('company_user', 'seat_type')) {
                    $table->string('seat_type', 30)->default('standard_operator')->after('is_active');
                }
                if (!Schema::hasColumn('company_user', 'ai_access_mode')) {
                    $table->string('ai_access_mode', 20)->default('inherit')->after('seat_type');
                }
                if (!Schema::hasColumn('company_user', 'allowed_verticals_json')) {
                    $table->json('allowed_verticals_json')->nullable()->after('ai_access_mode');
                }
            });
        }

        if (Schema::hasTable('company_user_branches')) {
            Schema::table('company_user_branches', function (Blueprint $table) {
                if (!Schema::hasColumn('company_user_branches', 'is_active')) {
                    $table->boolean('is_active')->default(true)->after('branch_id');
                }
                if (!Schema::hasColumn('company_user_branches', 'is_default')) {
                    $table->boolean('is_default')->default(false)->after('is_active');
                }
                if (!Schema::hasColumn('company_user_branches', 'role_id_override')) {
                    $table->unsignedInteger('role_id_override')->nullable()->after('is_default');
                }
                if (!Schema::hasColumn('company_user_branches', 'allowed_warehouse_ids_json')) {
                    $table->json('allowed_warehouse_ids_json')->nullable()->after('role_id_override');
                }
                if (!Schema::hasColumn('company_user_branches', 'capability_denials_json')) {
                    $table->json('capability_denials_json')->nullable()->after('allowed_warehouse_ids_json');
                }
            });
        }

        if (Schema::hasTable('company_menu_switches')) {
            Schema::table('company_menu_switches', function (Blueprint $table) {
                if (!Schema::hasColumn('company_menu_switches', 'branch_id')) {
                    $table->unsignedBigInteger('branch_id')->nullable()->after('company_id');
                }
                if (!Schema::hasColumn('company_menu_switches', 'role_id')) {
                    $table->unsignedInteger('role_id')->nullable()->after('branch_id');
                }
            });
            $this->upgradeMenuSwitchesIndexes();
        }

        if (Schema::hasTable('company_license_audits')) {
            Schema::table('company_license_audits', function (Blueprint $table) {
                if (!Schema::hasColumn('company_license_audits', 'company_group_id')) {
                    $table->unsignedBigInteger('company_group_id')->nullable()->after('company_id');
                }
                if (!Schema::hasColumn('company_license_audits', 'branch_id')) {
                    $table->unsignedBigInteger('branch_id')->nullable()->after('company_group_id');
                }
                if (!Schema::hasColumn('company_license_audits', 'target_user_id')) {
                    $table->unsignedInteger('target_user_id')->nullable()->after('branch_id');
                }
                if (!Schema::hasColumn('company_license_audits', 'ip_address')) {
                    $table->string('ip_address', 45)->nullable()->after('after_json');
                }
            });
        }
    }

    private function upgradeMenuSwitchesIndexes(): void
    {
        $driver = DB::getDriverName();
        if ($driver === 'mysql') {
            $indexes = collect(DB::select('SHOW INDEX FROM company_menu_switches'))->pluck('Key_name')->unique()->all();
            if (in_array('company_menu_switches_company_id_menu_key_unique', $indexes, true)) {
                Schema::table('company_menu_switches', function (Blueprint $table) {
                    $table->dropUnique('company_menu_switches_company_id_menu_key_unique');
                });
            }
            $indexes = collect(DB::select('SHOW INDEX FROM company_menu_switches'))->pluck('Key_name')->unique()->all();
            if (!in_array('cms_company_branch_role_key_unique', $indexes, true)) {
                Schema::table('company_menu_switches', function (Blueprint $table) {
                    $table->unique(['company_id', 'branch_id', 'role_id', 'menu_key'], 'cms_company_branch_role_key_unique');
                });
            }
            if (!in_array('cms_company_branch_role_idx', $indexes, true)) {
                Schema::table('company_menu_switches', function (Blueprint $table) {
                    $table->index(['company_id', 'branch_id', 'role_id'], 'cms_company_branch_role_idx');
                });
            }
        } elseif ($driver === 'sqlite') {
            try {
                DB::statement('DROP INDEX IF EXISTS company_menu_switches_company_id_menu_key_unique');
                DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS cms_company_branch_role_key_unique ON company_menu_switches (company_id, branch_id, role_id, menu_key)');
                DB::statement('CREATE INDEX IF NOT EXISTS cms_company_branch_role_idx ON company_menu_switches (company_id, branch_id, role_id)');
            } catch (\Throwable) {
            }
        }
    }

    public function down(): void
    {
        // Additive safety migration; rollback omits destructive column drops on populated tables.
        Schema::dropIfExists('company_branch_capabilities');
    }
};
