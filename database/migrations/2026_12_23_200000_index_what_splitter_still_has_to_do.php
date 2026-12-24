<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The scheduler asks every minute whether anything waits: that question has to be answered from an index.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('splitter_families', fn (Blueprint $table) => $table->index('unsettled_at'));
        Schema::table('splitter_parts', fn (Blueprint $table) => $table->index('ending_at'));
    }

    public function down(): void
    {
        Schema::table('splitter_families', fn (Blueprint $table) => $table->dropIndex(['unsettled_at']));
        Schema::table('splitter_parts', fn (Blueprint $table) => $table->dropIndex(['ending_at']));
    }
};
