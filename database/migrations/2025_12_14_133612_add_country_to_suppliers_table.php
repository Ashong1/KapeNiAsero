<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Databases created before `country` was added to create_suppliers_table still need it here.
     * New databases already have it.
     */
    public function up(): void
    {
        if (Schema::hasColumn('suppliers', 'country')) {
            return;
        }

        Schema::table('suppliers', function (Blueprint $table) {
            $table->string('country')->default('Philippines')->after('email');
        });
    }

    /**
     * The column belongs to create_suppliers_table, which drops the whole table on rollback.
     */
    public function down(): void
    {
        //
    }
};
