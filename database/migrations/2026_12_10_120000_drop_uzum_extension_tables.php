<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('uzum_extension_commands');
        Schema::dropIfExists('uzum_extension_snapshots');
    }

    public function down(): void
    {
        // Расширение Uzum выведено из эксплуатации в пользу прямого серверного OpenAPI.
    }
};
