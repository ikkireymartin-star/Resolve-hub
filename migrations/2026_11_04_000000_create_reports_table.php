<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reports', function (Blueprint $table) {
            $table->increments('report_id');
            $table->string('title', 180)->default('Community Issue');
            $table->text('description');
            $table->string('category', 80);
            $table->string('location', 255);
            $table->string('status', 40)->default('Pending');
            $table->string('priority', 40)->default('Normal');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reports');
    }
};
