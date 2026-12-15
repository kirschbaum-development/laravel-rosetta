package jobs

import (
	"context"
	"time"

	"go.laravel.com/db"
	"go.laravel.com/queue"

	"app/crm"
)

// FindDuplicateContacts is the PHP app's App\Jobs\FindDuplicateContacts.
// Its fields, their json tags and its JobName must match the PHP class:
// they're how the two apps agree on the job.
type FindDuplicateContacts struct {
	RunID int64 `json:"run_id"`
}

func (FindDuplicateContacts) JobName() string { return "find-duplicate-contacts" }

// JobOptions is the PHP job's retry policy ($tries, $timeout).
func (FindDuplicateContacts) JobOptions() queue.Options {
	return queue.Options{Tries: 1, Timeout: 10 * time.Minute}
}

// Handle finds the run's duplicate contacts, step by step as the PHP job's
// handle() does, in the CRM's database.
func (j FindDuplicateContacts) Handle(ctx context.Context) error {
	ctx = db.Connection(ctx, "crm")
	run := db.Table("dedupe_runs").WhereEq("id", j.RunID)

	claimed, err := db.Table("dedupe_runs").WhereEq("id", j.RunID).WhereEq("status", "queued").
		Update(ctx, db.Values{"status": "running", "started_at": crm.Now()})
	if err != nil || claimed == 0 {
		return err
	}
	threshold, err := run.Value[float64](ctx, "threshold")
	if err != nil {
		return err
	}

	start := time.Now()
	contacts, err := db.Table("contacts").Select("id", "normalized_name").OrderBy("id").Get[crm.Contact](ctx)
	if err != nil {
		return err
	}
	loaded := time.Since(start)

	start = time.Now()
	found, err := crm.FindDuplicates(contacts, threshold)
	if err != nil {
		return err
	}
	computed := time.Since(start)

	start = time.Now()
	if err := crm.Store(ctx, found, j.RunID); err != nil {
		return err
	}
	written := time.Since(start)

	_, err = run.Update(ctx, db.Values{
		"status":      "finished",
		"contacts":    found.Contacts,
		"compared":    found.Compared,
		"duplicates":  len(found.Pairs),
		"checksum":    found.Checksum,
		"load_ms":     loaded.Milliseconds(),
		"compute_ms":  computed.Milliseconds(),
		"write_ms":    written.Milliseconds(),
		"finished_at": crm.Now(),
	})

	return err
}

// Failed marks the run as failed, as the PHP job's failed() does.
func (j FindDuplicateContacts) Failed(ctx context.Context, err error) error {
	_, updateErr := db.Table("dedupe_runs").WhereEq("id", j.RunID).Update(db.Connection(ctx, "crm"), db.Values{
		"status":      "failed",
		"error":       err.Error(),
		"finished_at": crm.Now(),
	})

	return updateErr
}
