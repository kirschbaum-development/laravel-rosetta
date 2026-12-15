package main

import (
	"context"
	"encoding/json/v2"
	"errors"
	"fmt"
	"os"
	"time"

	"github.com/redis/go-redis/v9"
	"go.laravel.com/db"
	"go.laravel.com/db/postgres"
	"go.laravel.com/queue"
	"go.laravel.com/queue/redisqueue"
)

type Ping struct {
	RunID int `json:"run_id"`
}

func (Ping) JobName() string              { return "interop.ping" }
func (Ping) Handle(context.Context) error { return nil }

func main() {
	if err := run(os.Args[1:]); err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
}

func run(args []string) error {
	if len(args) != 3 || (args[0] != "redis" && args[0] != "database") ||
		(args[1] != "push" && args[1] != "pop") || args[2] == "" {
		return errors.New("usage: interop <redis|database> <push|pop> <queue>")
	}
	backend, action, name := args[0], args[1], args[2]
	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()

	var driver queue.Driver
	switch backend {
	case "redis":
		url := os.Getenv("REDIS_URL")
		if url == "" {
			return errors.New("REDIS_URL is required")
		}
		opts, err := redis.ParseURL(url)
		if err != nil {
			return err
		}
		client := redis.NewClient(opts)
		defer client.Close()
		driver = redisqueue.New(client, 0)
	case "database":
		url := os.Getenv("DATABASE_URL")
		if url == "" {
			return errors.New("DATABASE_URL is required")
		}
		conn, err := db.Open(db.Config{URL: url}, postgres.Driver)
		if err != nil {
			return err
		}
		defer conn.Close()
		driver = queue.NewDatabaseDriver(conn, "jobs")
	}

	if action == "push" {
		return push(ctx, driver, name)
	}
	return pop(ctx, driver, name)
}

func push(ctx context.Context, driver queue.Driver, name string) error {
	q, err := queue.New(queue.Config{
		Default: "probe",
		Connections: map[string]queue.Connection{
			"probe": {Driver: driver, Queue: name},
		},
		Jobs: []any{Ping{}},
	})
	if err != nil {
		return err
	}
	_, err = q.Dispatch(ctx, Ping{RunID: 42})
	return err
}

func pop(ctx context.Context, driver queue.Driver, name string) error {
	job, err := driver.Reserve(ctx, []string{name})
	if err != nil {
		return err
	}
	if job == nil {
		return fmt.Errorf("no available job on %q", name)
	}
	var payload struct {
		Version      int            `json:"version"`
		ID           string         `json:"id"`
		Job          string         `json:"job"`
		Data         map[string]int `json:"data"`
		DispatchedAt int64          `json:"dispatched_at"`
	}
	if err := json.Unmarshal(job.Payload(), &payload); err != nil {
		return fmt.Errorf("decode reserved job: %w", err)
	}
	if payload.Version != 1 || payload.ID == "" || payload.DispatchedAt <= 0 ||
		payload.Job != "interop.ping" || len(payload.Data) != 1 || payload.Data["run_id"] != 42 {
		return errors.New("expected a portable v1 interop.ping with data {\"run_id\":42}")
	}
	deleted, err := job.Delete(ctx)
	if err != nil {
		return err
	}
	if !deleted {
		return errors.New("lost reservation before acknowledgement")
	}
	return nil
}
