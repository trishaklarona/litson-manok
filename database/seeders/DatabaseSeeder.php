<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Creates the three branches and the first owner/staff login accounts if missing.
     * Safe to re-run. After this, the owner creates every other account on the Staff page.
     * Change these passwords right after the first login (My password).
     */
    public function run(): void
    {
        $branches = [
            ['branch_name' => 'Calauan Plaza', 'location' => 'Calauan, Laguna', 'photo' => 'images/ccalauan.jpg',
             'description' => 'Main hub at Calauan Plaza, the highest production of the three.'],
            ['branch_name' => 'Dayap Palengke', 'location' => 'Dayap, Calauan, Laguna', 'photo' => 'images/dayap.jpg',
             'description' => 'Community branch at Dayap Palengke with steady, loyal customers.'],
            ['branch_name' => 'San Pablo City', 'location' => 'San Pablo City, Laguna', 'photo' => 'images/sanpablo.jpg',
             'description' => 'Newest branch, serving San Pablo City.'],
        ];

        foreach ($branches as $data) {
            $branch = Branch::firstOrCreate(['branch_name' => $data['branch_name']], $data);
            // Fill in a photo/description that is still empty, without overwriting the owner's edits
            $branch->fill(array_filter(['photo' => $branch->photo ?: $data['photo'], 'description' => $branch->description ?: $data['description']]))->save();
        }

        // Calauan Plaza is the commissary (where chicken is bought and marinated), unless one is already set
        if (!Branch::where('is_commissary', true)->exists()) {
            Branch::where('branch_name', 'Calauan Plaza')->update(['is_commissary' => true]);
        }

        User::firstOrCreate(['username' => 'owner'], [
            'name' => 'Shop Owner', 'password' => 'owner123', 'role' => 'owner',
        ]);
        User::firstOrCreate(['username' => 'staff'], [
            'name' => 'Shop Staff', 'password' => 'staff123', 'role' => 'staff',
            'branch_id' => Branch::where('branch_name', 'Calauan Plaza')->value('branch_id'),
        ]);
    }
}
