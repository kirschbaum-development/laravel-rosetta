use std::time::Instant;

use laravel::db::{self, col, values};
use laravel::queue::{Queueable, job};
use laravel::task;

use crate::crm;

/// The PHP app's `App\Jobs\FindDuplicateContacts`.
/// Its fields and its job name must match the PHP class: they're how the two
/// apps agree on the job.
#[derive(Debug, Clone, Queueable)]
pub struct FindDuplicateContacts {
    pub run_id: i64,
}

#[job(name = "find-duplicate-contacts", tries = 1, timeout = 10.minutes())]
impl FindDuplicateContacts {
    /// Find the run's duplicate contacts, step by step as the PHP job's
    /// `handle()` does, in the CRM's database.
    async fn handle(self) -> laravel::Result<()> {
        let run = db::table("dedupe_runs")
            .connection("crm")
            .filter(col("id").eq(self.run_id));

        let claimed = run
            .clone()
            .filter(col("status").eq("queued"))
            .update(values! { status: "running", started_at: crm::now() })
            .await?;
        if claimed == 0 {
            return Ok(());
        }
        let threshold: f64 = run
            .value("threshold")
            .await?
            .ok_or_else(|| laravel::Error::msg(format!("dedupe run {} not found", self.run_id)))?;

        let start = Instant::now();
        let contacts: Vec<(i64, String)> = db::table("contacts")
            .connection("crm")
            .select(["id", "normalized_name"])
            .order_by("id")
            .get()
            .await?;
        let loaded = start.elapsed();

        // The comparison is CPU-bound: run it off the async runtime.
        let start = Instant::now();
        let found = task::spawn_blocking(move || crm::find_duplicates(&contacts, threshold)).await??;
        let computed = start.elapsed();

        let start = Instant::now();
        crm::store(&found, self.run_id).await?;
        let written = start.elapsed();

        run.update(values! {
            status: "finished",
            contacts: found.contacts as i64,
            compared: found.compared,
            duplicates: found.pairs.len() as i64,
            checksum: found.checksum,
            load_ms: loaded.as_millis() as i64,
            compute_ms: computed.as_millis() as i64,
            write_ms: written.as_millis() as i64,
            finished_at: crm::now(),
        })
        .await?;

        Ok(())
    }

    /// Mark the run as failed, as the PHP job's `failed()` does.
    async fn failed(self, error: &laravel::Error) {
        let _ = db::table("dedupe_runs")
            .connection("crm")
            .filter(col("id").eq(self.run_id))
            .update(values! { status: "failed", error: error.to_string(), finished_at: crm::now() })
            .await;
    }
}
