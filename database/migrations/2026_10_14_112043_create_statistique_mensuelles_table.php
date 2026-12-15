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
        Schema::create('statistique_mensuelles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proprietaire_id')->constrained()->onDelete('cascade');
            $table->date('periode');
            $table->string('metrique');
            $table->decimal('valeur', 15, 2);
            $table->timestamps();

            $table->unique(['proprietaire_id', 'periode', 'metrique']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('statistique_mensuelles');
    }
};
