package crm

import "testing"

// The expected values come from running the PHP implementation
// (App\Crm\DuplicateFinder) with serialize_precision=-1, not from reasoning
// about what the code should return.

func TestJaroWinklerMatchesPHP(t *testing.T) {
	cases := []struct {
		a, b string
		want float64
	}{
		{"kimberly hernandez", "kimbelry hernandez", 0.9888888888888889},
		{"martha", "marhta", 0.9611111111111111},
		{"dixon", "dicksonx", 0.8133333333333332},
		{"anna", "anna", 1},
		{"abc", "xyz", 0},
		{"", "", 1},
	}

	for _, c := range cases {
		if got := JaroWinkler(c.a, c.b); got != c.want {
			t.Errorf("JaroWinkler(%q, %q) = %v, PHP says %v", c.a, c.b, got, c.want)
		}
	}
}

func TestFindDuplicatesMatchesPHP(t *testing.T) {
	contacts := []Contact{{1, "anna lee"}, {2, "ana lee"}, {3, "bob stone"}, {4, "anna leee"}, {5, "bobb stone"}, {6, "carl"}}

	got, err := FindDuplicates(contacts, 0.93)
	if err != nil {
		t.Fatal(err)
	}

	want := []Pair{{1, 2, 0.9666666666666667}, {1, 4, 0.9777777777777777}, {2, 4, 0.9407407407407408}, {3, 5, 0.9766666666666667}}
	if got.Contacts != 6 || got.Compared != 4 || got.Checksum != 279274 || len(got.Pairs) != len(want) {
		t.Fatalf("got %+v, PHP finds 6 contacts, 4 comparisons, checksum 279274 and 4 pairs", got)
	}
	for i := range want {
		if got.Pairs[i] != want[i] {
			t.Errorf("pair %d = %+v, PHP finds %+v", i, got.Pairs[i], want[i])
		}
	}
}

func TestAnEmptyNameFailsTheSearch(t *testing.T) {
	if _, err := FindDuplicates([]Contact{{1, "anna"}, {7, ""}}, 0.93); err == nil {
		t.Fatal("an empty name should fail the search, as PHP's $name[0] does")
	}
}

func TestStoredFloatHasPHPsPrecision(t *testing.T) {
	if got := StoredFloat(0.9473809523809523); got != 0.94738095238095 {
		t.Errorf("StoredFloat = %v, PHP stores 0.94738095238095", got)
	}
}
