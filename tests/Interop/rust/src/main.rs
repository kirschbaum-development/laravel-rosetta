use std::env;
use std::sync::atomic::{AtomicBool, Ordering};

use laravel::Application;
use laravel::config::{Env, queue::FailedJobs};
use laravel::event::Event;
use laravel::queue::events::{JobOutcome, JobProcessed};
use laravel::queue::{self, Attempt, Queueable, job};
use laravel::testing::MakesConsoleRequests;
use laravel::time::ToSpan;

const USAGE: &str = "usage: rosetta-interop <redis|database|sqs> <push|pop> <queue>";
static ACKED: AtomicBool = AtomicBool::new(false);

#[derive(Queueable)]
struct Ping {
    run_id: u32,
}

#[job(name = "interop.ping")]
impl Ping {
    async fn handle(self, attempt: &Attempt) {
        if self.run_id != 42 {
            eprintln!("expected run_id 42, got {}", self.run_id);
            attempt.release(0.seconds());
        }
    }
}

#[tokio::main]
async fn main() -> Result<(), Box<dyn std::error::Error>> {
    let args: Vec<_> = env::args().skip(1).collect();
    let [driver, action, queue] = args.as_slice() else {
        return Err(USAGE.into());
    };
    if !matches!(action.as_str(), "push" | "pop") || queue.trim().is_empty() {
        return Err(USAGE.into());
    }
    let url_key = match driver.as_str() {
        "redis" => "REDIS_URL",
        "database" => "DATABASE_URL",
        "sqs" => "AWS_ENDPOINT_URL_SQS",
        _ => return Err(USAGE.into()),
    };
    let url = env::var(url_key)
        .ok()
        .filter(|url| !url.trim().is_empty())
        .ok_or_else(|| format!("{url_key} is required"))?;
    let env = Env::from_iter([
        (url_key, url.as_str()),
        ("QUEUE_CONNECTION", driver.as_str()),
        ("REDIS_QUEUE", queue.as_str()),
        ("DB_QUEUE", queue.as_str()),
        ("SQS_QUEUE", queue.as_str()),
        ("AWS_DEFAULT_REGION", "us-east-1"),
        ("AWS_ACCESS_KEY_ID", "test"),
        ("AWS_SECRET_ACCESS_KEY", "test"),
    ]);
    let app = Application::configure()
        .replace_env(env)
        .with_config(|config, _| config.queue.failed = FailedJobs::Discard)
        .with_events(|events, _| {
            // An empty queue or failed job can still yield a zero command exit code.
            events.listen(|event: Event<JobProcessed>| async move {
                if event.job.name == "interop.ping"
                    && matches!(event.outcome, JobOutcome::Succeeded)
                {
                    ACKED.store(true, Ordering::Relaxed);
                }
            });
        })
        .try_create()?;

    if action == "push" {
        app.scope(async || queue::dispatch(Ping { run_id: 42 }).await)
            .await
            .map_err(|error| error.to_string())?;
    } else {
        let result = app
            .command("queue:work --max-jobs=1 --stop-when-empty")
            .await;
        if result.exit_code() != 0 || !ACKED.load(Ordering::Relaxed) {
            return Err(format!(
                "no interop.ping acknowledged on {queue}: {}{}",
                result.output(),
                result.error_output()
            )
            .into());
        }
    }
    Ok(())
}
