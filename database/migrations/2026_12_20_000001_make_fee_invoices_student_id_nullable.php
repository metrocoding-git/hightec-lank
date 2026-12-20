<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Item Sell "Sell to: Other" has no student, but every sale also creates a
 * fee_invoices row, whose student_id did not allow NULL — so selling to
 * "Other" failed ("Column 'student_id' cannot be null"). The foreign key to
 * students stays; it simply allows an empty value now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fee_invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('student_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Only possible while no invoice is without a student.
        Schema::table('fee_invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('student_id')->nullable(false)->change();
        });
    }
};
