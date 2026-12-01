<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('slide_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId("user_id")->constrained()->cascadeOnDelete();
            $table->foreignId("slide_id")->constrained()->cascadeOnDelete();
            $table->timestamp("viewed+_at");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('slide_views');
    }
};