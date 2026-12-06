<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cola de impresión: tickets que mandan los equipos sin QZ Tray (celulares, tablets) y que imprime la
 * computadora de la sucursal que tiene abierto el puente de impresión (/pos/print-bridge).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->index()->constrained('restaurants')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('print_station_id')->nullable()->constrained('print_stations')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete()->comment('Quién lo mandó');
            $table->string('station_name', 60);
            $table->string('mode', 10)->comment('network = ESC/POS a host:port, silent = HTML a una impresora instalada');
            $table->string('host', 60)->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->string('printer_name', 120)->nullable();
            $table->unsignedSmallInteger('width')->default(80);
            $table->text('payload')->comment('ESC/POS en base64 (network) o el HTML del ticket (silent)');
            $table->string('status', 10)->default('pending')->comment('pending, printing, done, failed, expired');
            $table->string('error', 255)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('printed_at')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_jobs');
    }
};
