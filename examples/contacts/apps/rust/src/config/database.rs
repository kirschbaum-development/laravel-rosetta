use laravel::config::database::{ConnectionConfig, Database};
use laravel::config::{self, Env};

#[config::section]
fn database(env: &Env) -> Database {
    let mut database = Database::from_env(env);

    database
        .add_connection(
            "postgres",
            ConnectionConfig::new("postgres://postgres@127.0.0.1/laravel"),
        )
        .apply_env(env);

    // The PHP CRM's database, read and written by the duplicate search.
    let crm_url: Option<String> = env.get("CRM_DATABASE_URL");
    database.add_connection(
        "crm",
        ConnectionConfig::new(crm_url.unwrap_or_else(|| "postgres://postgres@127.0.0.1/rosetta_crm".to_owned())),
    );

    database
}
