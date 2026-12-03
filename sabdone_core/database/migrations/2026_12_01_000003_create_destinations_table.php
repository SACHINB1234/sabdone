<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('destinations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('category', 32)->default('temple');
            $table->text('biography')->nullable();
            $table->string('image_url')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('nearest_airport_code', 8)->nullable();
            $table->string('nearest_railway_code', 8)->nullable();
            $table->unsignedSmallInteger('priority_rank')->default(100);
            $table->string('badge_text', 40)->nullable();
            $table->string('current_crowd_level', 16)->default('low');
            $table->string('crowd_alert_note')->nullable();
            $table->boolean('is_published')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('destinations');
    }
};
