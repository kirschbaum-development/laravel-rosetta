package jobs

import (
	"encoding/json/v2"
	"os"
	"testing"
)

// The PHP app pins what it sends for this job in a reviewed fixture
// (apps/php/tests/rosetta/find-duplicate-contacts.json, checked by its
// FindDuplicateContactsPayloadTest). Reading the same file here catches the
// two apps drifting apart.
func TestItReadsThePHPPayload(t *testing.T) {
	file, err := os.ReadFile("../../php/tests/rosetta/find-duplicate-contacts.json")
	if err != nil {
		t.Fatal(err)
	}

	var fixture struct {
		Version int            `json:"version"`
		Job     string         `json:"job"`
		Data    map[string]any `json:"data"`
	}
	if err := json.Unmarshal(file, &fixture); err != nil {
		t.Fatal(err)
	}
	if fixture.Version != 1 || fixture.Job != (FindDuplicateContacts{}).JobName() {
		t.Fatalf("the fixture is version %d of %q, want version 1 of %q", fixture.Version, fixture.Job, (FindDuplicateContacts{}).JobName())
	}

	data, err := json.Marshal(fixture.Data)
	if err != nil {
		t.Fatal(err)
	}
	var job FindDuplicateContacts
	if err := json.Unmarshal(data, &job); err != nil {
		t.Fatal(err)
	}
	if job.RunID != 42 {
		t.Errorf("RunID = %d, the fixture sends 42", job.RunID)
	}
}
