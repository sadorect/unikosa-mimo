<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Set when an administrator searched while signed in as the member.
            $table->foreignId('impersonator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 30);
            $table->string('term', 200)->nullable();
            $table->json('filters')->nullable();
            $table->unsignedInteger('results_count')->default(0);
            // Kept for signed-out visitors only; it is all that identifies them.
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('searched_at');

            $table->index(['user_id', 'searched_at']);
            $table->index(['source', 'searched_at']);
            $table->index(['ip_address', 'searched_at']);
            $table->index('searched_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_logs');
    }
};
