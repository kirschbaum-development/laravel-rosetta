// Compile the consumer and its handler scaffold in a separate crate so
// the generated registration never shadows the transport probe's Ping.
mod generated;

use laravel::queue::Queueable;

#[tokio::test]
async fn generated_job_accepts_the_php_payload() {
    let job = generated::rosetta::Ping::__restore(serde_json::json!({"run_id": 42}))
        .await
        .unwrap();
    assert_eq!(job.run_id, 42);
}
