<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        User::create([
            'name' => 'Admin User',
            'email' => 'admin@lemasculin.com',
            'password' => Hash::make('password'),
            'role' => 'admin',
        ]);

        User::create([
            'name' => 'Manager User',
            'email' => 'manager@lemasculin.com',
            'password' => Hash::make('password'),
            'role' => 'manager',
        ]);
        
        User::create([
            'name' => 'Staff User',
            'email' => 'staff@lemasculin.com',
            'password' => Hash::make('password'),
            'role' => 'staff',
        ]);
    }
}
