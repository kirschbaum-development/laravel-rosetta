package bootstrap

import (
	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/postgres"

	"app/database/migrations"
	"app/jobs"
)

func Options() laravel.Options {
	return laravel.Options{
		Drivers:    []db.Driver{postgres.Driver},
		Migrations: migrations.All,
		Jobs:       jobs.All,
		Configure:  configure,
	}
}

// configure adds the PHP CRM's database, which the duplicate search reads
// and writes.
func configure(cfg *config.Config, env *config.Env) {
	if cfg.Database.Connections == nil {
		cfg.Database.Connections = map[string]config.Connection{}
	}
	cfg.Database.Connections["crm"] = config.Connection{
		URL: env.String("CRM_DATABASE_URL", "postgres://postgres@127.0.0.1/rosetta_crm"),
	}
}
