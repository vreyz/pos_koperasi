<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financing_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('financing_id')->constrained()->cascadeOnDelete();
            $t->string('label', 100);
            $t->string('file_path');
            $t->string('file_name');
            $t->unsignedInteger('size')->default(0);
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financing_documents');
    }
};
