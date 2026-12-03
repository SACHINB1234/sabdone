<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('temple_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('destination_id')->constrained()->cascadeOnDelete();
            $table->string('type', 24);
            $table->string('label');
            $table->date('slot_date')->index();
            $table->time('starts_at');
            $table->time('ends_at');
            $table->unsignedInteger('quota');
            $table->unsignedInteger('booked_count')->default(0);
            $table->decimal('price', 10, 2)->default(0);
            $table->text('stream_url')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('temple_slots');
    }
};
