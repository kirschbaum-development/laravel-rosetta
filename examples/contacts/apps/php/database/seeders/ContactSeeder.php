<?php

namespace Database\Seeders;

use App\Crm\DemoDatabase;
use Illuminate\Database\Connection;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Seeds the CRM with contacts, 30% of them with a typo in the name, the way
 * years of manual entry, imports, and web forms leave a real contact list.
 *
 * The data is deterministic: the same seed produces the same contacts on
 * every machine, so the duplicate search always compares the same
 * 17,312,117 pairs for 20,000 contacts.
 *
 *   php artisan db:seed --class=ContactSeeder
 *   CRM_CONTACTS=50000 php artisan db:seed --class=ContactSeeder
 */
class ContactSeeder extends Seeder
{
    private const FIRST_NAMES = ['james', 'mary', 'robert', 'patricia', 'john', 'jennifer', 'michael', 'linda', 'david', 'elizabeth', 'william', 'barbara', 'richard', 'susan', 'joseph', 'jessica', 'thomas', 'sarah', 'charles', 'karen', 'christopher', 'lisa', 'daniel', 'nancy', 'matthew', 'betty', 'anthony', 'margaret', 'mark', 'sandra', 'donald', 'ashley', 'steven', 'kimberly', 'paul', 'emily', 'andrew', 'donna', 'joshua', 'michelle'];

    private const LAST_NAMES = ['smith', 'johnson', 'williams', 'brown', 'jones', 'garcia', 'miller', 'davis', 'rodriguez', 'martinez', 'hernandez', 'lopez', 'gonzalez', 'wilson', 'anderson', 'thomas', 'taylor', 'moore', 'jackson', 'martin', 'lee', 'perez', 'thompson', 'white', 'harris', 'sanchez', 'clark', 'ramirez', 'lewis', 'robinson', 'walker', 'young', 'allen', 'king', 'wright', 'scott', 'torres', 'nguyen', 'hill', 'flores'];

    private const COMPANIES = ['Acme Corp', 'Globex', 'Initech', 'Umbrella', 'Hooli', 'Stark Industries', 'Wayne Enterprises', 'Wonka', 'Soylent', 'Cyberdyne', 'Tyrell', 'Massive Dynamic', 'Vandelay Industries', 'Pied Piper', 'Dunder Mifflin'];

    private const DOMAINS = ['gmail.com', 'outlook.com', 'yahoo.com', 'icloud.com', 'proton.me', 'company.com'];

    private int $state = 2463534242;

    public function run(): void
    {
        $count = (int) env('CRM_CONTACTS', 20000);
        $db = DemoDatabase::crm();

        $db->transaction(function () use ($db, $count) {
            $db->statement('LOCK TABLE dedupe_runs IN ACCESS EXCLUSIVE MODE');
            if (! app()->environment('testing') && $db->table('dedupe_runs')->whereIn('status', ['queued', 'running'])->exists()) {
                throw new RuntimeException('Wait for queued and running searches to finish before reseeding.');
            }

            // Only contact IDs are deterministic. Never reuse a run ID from Redis.
            $db->statement('TRUNCATE dedupe_runs, duplicate_pairs CONTINUE IDENTITY');
            $db->statement('TRUNCATE contacts RESTART IDENTITY');
            $this->insertContacts($db, $count);
        });

        $this->command?->info(number_format($count).' contacts seeded.');
    }

    private function insertContacts(Connection $db, int $count): void
    {
        $now = now();
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $name = $this->name();
            [$first, $last] = array_pad(explode(' ', $name, 2), 2, '');

            $rows[] = [
                'first_name' => ucfirst($first),
                'last_name' => ucfirst($last),
                'email' => str_replace(' ', '.', $name).($i % 7 === 0 ? $i % 100 : '').'@'.self::DOMAINS[$i % count(self::DOMAINS)],
                'phone' => sprintf('+1 (555) %03d-%04d', ($i * 7919) % 1000, ($i * 104729) % 10000),
                'company' => self::COMPANIES[($i * 31) % count(self::COMPANIES)],
                'normalized_name' => $name,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($rows) === 1000) {
                $db->table('contacts')->insert($rows);
                $rows = [];
            }
        }

        if ($rows !== []) {
            $db->table('contacts')->insert($rows);
        }
    }

    /**
     * A lowercase "first last" name; 30% have a typo: a missing, wrong, or
     * swapped letter.
     */
    private function name(): string
    {
        $name = self::FIRST_NAMES[$this->next() % count(self::FIRST_NAMES)].' '.self::LAST_NAMES[$this->next() % count(self::LAST_NAMES)];

        if ($this->next() % 10 < 3) {
            $pos = $this->next() % strlen($name);

            switch ($this->next() % 3) {
                case 0:
                    $name = substr($name, 0, $pos).substr($name, $pos + 1);
                    break;
                case 1:
                    $name[$pos] = chr(97 + $this->next() % 26);
                    break;
                default:
                    if ($pos + 1 < strlen($name)) {
                        $c = $name[$pos];
                        $name[$pos] = $name[$pos + 1];
                        $name[$pos + 1] = $c;
                    }
            }
        }

        return $name;
    }

    /**
     * xorshift32: the same sequence in every language.
     */
    private function next(): int
    {
        $x = $this->state;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;

        return $this->state = $x;
    }
}
