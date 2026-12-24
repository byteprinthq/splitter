<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('splitter_families', function (Blueprint $table): void {
            $table->id();
            // No foreign key: when a main server vanishes behind our back, its parts have to be seen in the check.
            $table->unsignedInteger('server_id')->unique();
            $table->string('name');
            $table->unsignedInteger('memory');
            $table->unsignedInteger('cpu');
            $table->unsignedInteger('disk');
            $table->integer('swap');
            $table->unsignedInteger('databases')->nullable();
            $table->unsignedInteger('backups');
            $table->unsignedInteger('ports')->nullable();
            $table->unsignedInteger('version')->default(0);
            // Set from the start of a change until every server has what the book says.
            $table->timestamp('unsettled_at')->nullable();
            $table->timestamp('changed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('splitter_parts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('family_id')->constrained('splitter_families')->cascadeOnDelete();
            $table->unsignedInteger('server_id')->nullable()->unique();
            // Sent by the browser: the same request twice makes one part.
            $table->uuid('made_with')->unique();
            $table->string('name');
            foreach (['memory', 'cpu', 'disk', 'databases', 'backups', 'ports'] as $what) {
                $table->unsignedInteger($what);
            }
            $table->boolean('port_on_top');
            $table->boolean('held')->default(false);
            $table->timestamp('changed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('splitter_eggs', function (Blueprint $table): void {
            $table->unsignedInteger('egg_id')->primary();
            $table->boolean('chosen')->default(false);
            $table->unsignedInteger('memory')->nullable();
            $table->unsignedInteger('cpu')->nullable();
            $table->unsignedInteger('disk')->nullable();
            $table->foreign('egg_id')->references('id')->on('eggs')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('splitter_eggs');
        Schema::dropIfExists('splitter_parts');
        Schema::dropIfExists('splitter_families');
    }
};
