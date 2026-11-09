<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The registrar's archive ledger reference (e.g. "TU-Civil-File8/Column 4-Page 2")
 * belongs on the graduate record, not only inside a verification log's notes.
 *
 * It is the paper provenance for the record: where in the physical convocation
 * register the award was confirmed. Keeping it on the student makes it visible
 * in the All Students table and detail view, and survives independently of the
 * verification request that happened to create the record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->string('archive_ref')->nullable()->after('student_id');
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn('archive_ref');
        });
    }
};
