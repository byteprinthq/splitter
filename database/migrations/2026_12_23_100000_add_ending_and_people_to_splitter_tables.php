<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('splitter_families', function (Blueprint $table): void {
            // Set when the main server is being deleted, together with the parts that are marked the same way.
            $table->timestamp('ending_at')->nullable();
            $table->boolean('ending_force')->default(false);
        });
        Schema::table('splitter_parts', function (Blueprint $table): void {
            // Set from the moment somebody confirmed that it goes until its server is gone.
            $table->timestamp('ending_at')->nullable();
            // Who was let in because he may use the main server, and with which rights.
            $table->json('people')->nullable();
        });
        // A part no longer gets unlimited swap: the next run of splitter:tick takes it away.
        DB::table('splitter_families')->where('swap', '<', 0)->update(['unsettled_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('splitter_parts', fn (Blueprint $table) => $table->dropColumn(['ending_at', 'people']));
        Schema::table('splitter_families', fn (Blueprint $table) => $table->dropColumn(['ending_at', 'ending_force']));
    }
};
