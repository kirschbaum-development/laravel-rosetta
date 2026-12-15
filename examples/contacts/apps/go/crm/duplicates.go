// Package crm is the CRM's duplicate search, ported line for line from the
// PHP app (apps/php/app/Crm/DuplicateFinder.php and DuplicateResult.php), so
// that it finds exactly the same pairs and stores exactly the same rows.
package crm

import (
	"context"
	"fmt"
	"slices"
	"sort"
	"strconv"
	"time"

	"go.laravel.com/db"
)

// Contact is a contact's ID and normalized name.
type Contact struct {
	ID             int64
	NormalizedName string
}

// Pair is two contacts that are likely the same person.
type Pair struct {
	ContactID   int64
	DuplicateID int64
	Score       float64
}

// Result is what a duplicate search found.
type Result struct {
	Contacts int
	Compared int64
	Checksum int64
	Pairs    []Pair
}

// FindDuplicates groups contacts by the first letter of their name and
// scores every pair inside a group with Jaro-Winkler similarity. Contacts
// must be in ID order.
func FindDuplicates(contacts []Contact, threshold float64) (Result, error) {
	blocks := map[byte][]int{}
	for i, contact := range contacts {
		// PHP's $name[0] throws on an empty name, which fails the job.
		if contact.NormalizedName == "" {
			return Result{}, fmt.Errorf("contact %d has an empty normalized name", contact.ID)
		}
		key := contact.NormalizedName[0]
		blocks[key] = append(blocks[key], i)
	}
	keys := make([]int, 0, len(blocks))
	for key := range blocks {
		keys = append(keys, int(key))
	}
	sort.Ints(keys)

	result := Result{Contacts: len(contacts)}
	for _, key := range keys {
		members := blocks[byte(key)]
		for x := 0; x < len(members); x++ {
			a := contacts[members[x]]
			for y := x + 1; y < len(members); y++ {
				b := contacts[members[y]]
				result.Compared++
				if score := JaroWinkler(a.NormalizedName, b.NormalizedName); score >= threshold {
					result.Pairs = append(result.Pairs, Pair{a.ID, b.ID, score})
					result.Checksum = (result.Checksum*31 + a.ID*7 + b.ID) % 1000000007
				}
			}
		}
	}

	return result, nil
}

// JaroWinkler is the Jaro-Winkler similarity of two ASCII strings, from 0 to 1.
func JaroWinkler(a, b string) float64 {
	la, lb := len(a), len(b)
	if la == 0 && lb == 0 {
		return 1
	}
	if la > 64 || lb > 64 {
		return jaroWinkler(a, b, make([]bool, la), make([]bool, lb))
	}
	var matchedA, matchedB [64]bool

	return jaroWinkler(a, b, matchedA[:la], matchedB[:lb])
}

func jaroWinkler(a, b string, matchedA, matchedB []bool) float64 {
	la, lb := len(a), len(b)
	rng := max(max(la, lb)/2-1, 0)
	matches := 0
	for i := 0; i < la; i++ {
		for j := max(0, i-rng); j < min(i+rng+1, lb); j++ {
			if !matchedB[j] && a[i] == b[j] {
				matchedA[i], matchedB[j] = true, true
				matches++
				break
			}
		}
	}
	if matches == 0 {
		return 0
	}

	transpositions, j := 0, 0
	for i := 0; i < la; i++ {
		if !matchedA[i] {
			continue
		}
		for !matchedB[j] {
			j++
		}
		if a[i] != b[j] {
			transpositions++
		}
		j++
	}

	m := float64(matches)
	jaro := (m/float64(la) + m/float64(lb) + (m-float64(transpositions)/2)/m) / 3.0
	prefix := 0
	for prefix < 4 && prefix < la && prefix < lb && a[prefix] == b[prefix] {
		prefix++
	}

	// The explicit conversion stops Go from fusing the multiply and the add
	// into one instruction (on arm64), which rounds differently from PHP.
	return jaro + float64(float64(prefix)*0.1*(1.0-jaro))
}

// Store writes the pairs for a run, a thousand rows per insert, as
// DuplicateResult::store() does.
func Store(ctx context.Context, result Result, runID int64) error {
	rows := make([]db.Values, 0, len(result.Pairs))
	for _, pair := range result.Pairs {
		rows = append(rows, db.Values{"dedupe_run_id": runID, "contact_id": pair.ContactID, "duplicate_id": pair.DuplicateID, "score": StoredFloat(pair.Score)})
	}
	for chunk := range slices.Chunk(rows, 1000) {
		if err := db.Table("duplicate_pairs").Insert(ctx, chunk...); err != nil {
			return err
		}
	}

	return nil
}

// StoredFloat is a float as Laravel PHP writes it to the database: as text
// with 14 significant digits, PHP's default precision.
func StoredFloat(value float64) float64 {
	rounded, _ := strconv.ParseFloat(strconv.FormatFloat(value, 'g', 14, 64), 64)

	return rounded
}

// Now is the current time as Laravel PHP writes now() to the database: in
// UTC, in whole seconds.
func Now() time.Time {
	return time.Now().UTC().Truncate(time.Second)
}
