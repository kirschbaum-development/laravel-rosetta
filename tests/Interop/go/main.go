package main

import (
	"context"
	"errors"
	"fmt"
	"os"
	"time"

	"github.com/redis/go-redis/v9"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/postgres"
	"go.laravel.com/queue"
	"go.laravel.com/queue/redisqueue"
	"go.laravel.com/queue/sqsqueue"
)

type Ping struct {
	RunID int `json:"run_id"`
}

func (Ping) JobName() string { return "interop.ping" }

func (p Ping) Handle(context.Context) error {
	if p.RunID != 42 {
		return fmt.Errorf("interop.ping: expected run_id 42, got %d", p.RunID)
	}
	return nil
}

func main() {
	if err := run(os.Args[1:]); err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
}

func run(args []string) error {
	if len(args) != 3 || (args[0] != "redis" && args[0] != "database" && args[0] != "sqs") ||
		(args[1] != "push" && args[1] != "pop") || args[2] == "" {
		return errors.New("usage: interop <redis|database|sqs> <push|pop> <queue>")
	}
	backend, action, name := args[0], args[1], args[2]
	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()

	var driver queue.Driver
	switch backend {
	case "sqs":
		endpoint := os.Getenv("AWS_ENDPOINT_URL_SQS")
		if endpoint == "" {
			return errors.New("AWS_ENDPOINT_URL_SQS is required")
		}
		driver = sqsqueue.New(config.SQS{
			Endpoint:    endpoint,
			Region:      "us-east-1",
			Credentials: config.AWSCredentials{AccessKeyID: "test", SecretAccessKey: "test"},
		}, sqsqueue.Options{})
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
	if action == "push" {
		_, err = q.Dispatch(ctx, Ping{RunID: 42})
		return err
	}
	return pop(ctx, q, name)
}

func pop(ctx context.Context, q *queue.Queue, name string) error {
	worker, err := q.Worker("probe")
	if err != nil {
		return err
	}
	job, err := worker.Reserve(ctx, []string{name})
	if err != nil {
		return err
	}
	if job == nil {
		return fmt.Errorf("no available job on %q", name)
	}
	result, err := worker.Process(ctx, job)
	if err != nil {
		return err
	}
	if result.Err != nil {
		return result.Err
	}
	if result.Name != (Ping{}).JobName() || result.Outcome != queue.Succeeded {
		return fmt.Errorf("expected interop.ping to succeed, got %q: %s", result.Name, result.Outcome)
	}
	return nil
}
