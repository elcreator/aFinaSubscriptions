<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R07: the payer's address given when a subscription was opened, and the names of the fields it lacked. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('afsub_addresses')) {
            Schema::create('afsub_addresses', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('subscription_id')->unique();
                // JSON as in an order's user_info.address; null when none was given or it is not needed any more.
                $table->text('address')->nullable();
                $table->string('missing', 64)->default('');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('afsub_addresses');
    }
};
