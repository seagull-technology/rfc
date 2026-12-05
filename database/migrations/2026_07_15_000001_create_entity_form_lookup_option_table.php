<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('entity_form_lookup_option')) {
            Schema::create('entity_form_lookup_option', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
                $table->foreignId('form_lookup_option_id')->constrained()->cascadeOnDelete();
                $table->timestamps();

                $table->unique(
                    ['entity_id', 'form_lookup_option_id'],
                    'entity_form_lookup_option_unique',
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('entity_form_lookup_option');
    }
};
