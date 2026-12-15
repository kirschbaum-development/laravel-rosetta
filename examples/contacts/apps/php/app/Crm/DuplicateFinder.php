<?php

namespace App\Crm;

/**
 * The CRM's duplicate search, as it has run in PHP for years.
 *
 * Contacts are grouped by the first letter of their normalized name
 * ("blocking"), and every pair inside a group is scored with Jaro-Winkler
 * similarity. PHP has no built-in Jaro-Winkler, so every comparison runs in
 * PHP code: millions of small loops, which is exactly where PHP is slow.
 */
final class DuplicateFinder
{
    /**
     * @param  array<int, string>  $names  normalized names by contact ID, in ID order
     */
    public function find(array $names, float $threshold): DuplicateResult
    {
        $blocks = [];

        foreach ($names as $id => $name) {
            $blocks[$name[0]][] = $id;
        }

        ksort($blocks, SORT_STRING);

        $result = new DuplicateResult(count($names));

        foreach ($blocks as $ids) {
            $count = count($ids);

            for ($x = 0; $x < $count; $x++) {
                $a = $names[$ids[$x]];

                for ($y = $x + 1; $y < $count; $y++) {
                    $result->compared++;
                    $score = self::jaroWinkler($a, $names[$ids[$y]]);

                    if ($score >= $threshold) {
                        $result->add($ids[$x], $ids[$y], $score);
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Jaro-Winkler similarity between two ASCII strings, from 0 to 1.
     */
    public static function jaroWinkler(string $a, string $b): float
    {
        $la = strlen($a);
        $lb = strlen($b);

        if ($la === 0 && $lb === 0) {
            return 1.0;
        }

        $range = max(intdiv(max($la, $lb), 2) - 1, 0);
        $matchedA = array_fill(0, $la, false);
        $matchedB = array_fill(0, $lb, false);
        $matches = 0;

        for ($i = 0; $i < $la; $i++) {
            $hi = min($i + $range + 1, $lb);

            for ($j = max(0, $i - $range); $j < $hi; $j++) {
                if (! $matchedB[$j] && $a[$i] === $b[$j]) {
                    $matchedA[$i] = true;
                    $matchedB[$j] = true;
                    $matches++;
                    break;
                }
            }
        }

        if ($matches === 0) {
            return 0.0;
        }

        $transpositions = 0;
        $j = 0;

        for ($i = 0; $i < $la; $i++) {
            if (! $matchedA[$i]) {
                continue;
            }

            while (! $matchedB[$j]) {
                $j++;
            }

            if ($a[$i] !== $b[$j]) {
                $transpositions++;
            }

            $j++;
        }

        $jaro = ($matches / $la + $matches / $lb + ($matches - $transpositions / 2) / $matches) / 3.0;

        $prefix = 0;

        while ($prefix < 4 && $prefix < $la && $prefix < $lb && $a[$prefix] === $b[$prefix]) {
            $prefix++;
        }

        return $jaro + $prefix * 0.1 * (1.0 - $jaro);
    }
}
