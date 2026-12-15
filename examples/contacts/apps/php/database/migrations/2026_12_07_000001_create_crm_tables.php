<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The CRM's tables. The PHP app owns the schema; the Go and Rust apps read
 * contacts and write duplicate pairs when they run the duplicate search.
 */
return new class extends Migration
{
    protected $connection = 'crm';

    public function up(): void
    {
        Schema::connection($this->connection)->create('contacts', function (Blueprint $table) {
            $table->id();
            $table->string('first_name');
            $table->string('last_name');
            $table->string('email');
            $table->string('phone');
            $table->string('company');
            $table->string('normalized_name')->index();
            $table->timestamps();
        });

        Schema::connection($this->connection)->create('dedupe_runs', function (Blueprint $table) {
            $table->id();
            $table->string('engine');
            $table->string('status')->default('queued');
            $table->float('threshold');
            $table->integer('contacts')->nullable();
            $table->bigInteger('compared')->nullable();
            $table->integer('duplicates')->nullable();
            $table->bigInteger('checksum')->nullable();
            $table->integer('load_ms')->nullable();
            $table->integer('compute_ms')->nullable();
            $table->integer('write_ms')->nullable();
            $table->text('error')->nullable();
            $table->dateTime('queued_at', 6);
            $table->dateTime('started_at', 6)->nullable();
            $table->dateTime('finished_at', 6)->nullable();
        });

        Schema::connection($this->connection)->create('duplicate_pairs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dedupe_run_id')->index();
            $table->foreignId('contact_id');
            $table->foreignId('duplicate_id');
            $table->float('score');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('duplicate_pairs');
        Schema::connection($this->connection)->dropIfExists('dedupe_runs');
        Schema::connection($this->connection)->dropIfExists('contacts');
    }
};
