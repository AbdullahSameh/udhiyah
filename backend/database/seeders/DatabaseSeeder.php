<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Empty on purpose: users come only from `app:create-user`, never with a known password. */
    public function run(): void {}
}
