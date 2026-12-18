<?php

declare(strict_types=1);

use Agovena\Modules\Domains\Catalog\DomainNameOption;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        (new DomainNameOption)->ensureForAllDomainProducts();
    }

    public function down(): void
    {
        // The option stays: removing it would empty the cart of every domain search again.
    }
};
