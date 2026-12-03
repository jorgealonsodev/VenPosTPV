//! The TPV in maintenance mode: the agent waits quietly and comes back.
//! Alone in its own test binary because it captures the log (see log_masking.rs).
mod support;

use agent_core::api::{ApiClient, HttpTiming, ProxyMode};
use agent_core::clock::SystemClock;
use agent_core::config::{Config, Destination, Destinations};
use agent_core::dedupe::DedupeStore;
use agent_core::job_loop::{Runner, RunnerDeps, Shutdown, Timing};
use agent_core::secret::AgentKey;
use agent_core::state::{AgentStatus, Connection, SharedState};
use std::io::Write;
use std::sync::atomic::AtomicBool;
use std::sync::{Arc, Mutex, RwLock};
use std::time::Duration;
use support::*;

#[derive(Clone, Default)]
struct Buf(Arc<Mutex<Vec<u8>>>);

impl Write for Buf {
    fn write(&mut self, b: &[u8]) -> std::io::Result<usize> {
        self.0.lock().unwrap().extend_from_slice(b);
        Ok(b.len())
    }
    fn flush(&mut self) -> std::io::Result<()> {
        Ok(())
    }
}

#[test]
fn maintenance_is_waited_out_quietly_and_pending_acks_are_sent_after() {
    let server = FakeServer::start();
    let dir = temp_dir("maintenance");
    let printer = MockPrinter::new();
    server.add_job(41, "ticket", None, b"SALE", 120_000);
    server.st().drop_results = 1;
    let state: SharedState = Arc::new(Mutex::new(AgentStatus::default()));
    let mut runner = Runner::new(RunnerDeps {
        api: ApiClient::new(
            &server.url,
            Some(AgentKey::parse(KEY).unwrap()),
            &HttpTiming::default(),
            ProxyMode::None,
        )
        .unwrap(),
        printer,
        dedupe: DedupeStore::open(dir.join("printed.json"), now_ms()),
        clock: Arc::new(SystemClock::new()),
        config: Arc::new(RwLock::new(Config {
            destinations: Destinations {
                ticket: Some(Destination::Cups {
                    queue: "TICKETS".into(),
                }),
                label: None,
            },
            ..Default::default()
        })),
        state: Arc::clone(&state),
        timing: Timing {
            backoff: vec![Duration::from_millis(5)],
            maintenance_min_wait: Duration::from_millis(50),
            maintenance_max_wait: Duration::from_millis(150),
            maintenance_default_wait: Duration::from_millis(100),
            ..Timing::default()
        },
        hostname: "PC".into(),
        key_store: None,
        status_dirty: Arc::new(AtomicBool::new(false)),
    });
    let buf = Buf::default();
    let b2 = buf.clone();
    let shutdown = Shutdown::new();
    let s2 = Arc::clone(&shutdown);
    let server_state = Arc::clone(&server.state);
    let h = std::thread::spawn(move || {
        let sub = tracing_subscriber::fmt()
            .with_max_level(tracing::Level::DEBUG)
            .with_ansi(false)
            .with_writer(move || b2.clone())
            .finish();
        tracing::subscriber::with_default(sub, || {
            // Printed, but the acknowledgement is lost: it stays pending.
            assert!(runner.poll_once().is_err());
            assert_eq!(runner.pending_acks(), 1);
            server_state.lock().unwrap().forced = Some(Forced::maintenance(Some(300)));
            runner.run(&s2);
        });
    });

    std::thread::sleep(Duration::from_millis(700));
    let acks_during = server.requests("POST", "/api/agent/v1/jobs/41/result").len();
    let st = state.lock().unwrap().clone();
    assert_eq!(st.connection, Connection::Maintenance);
    assert_eq!(st.message.as_deref(), Some("El TPV está en mantenimiento."));
    server.st().forced = None;
    std::thread::sleep(Duration::from_millis(400));
    shutdown.stop();
    h.join().unwrap();

    // Retry-After 300 s clamped to the 150 ms maximum here: a few attempts,
    // not the 5 ms error backoff (which would give ~100).
    let attempts = acks_during - 1;
    assert!((2..=8).contains(&attempts), "{attempts} attempts");
    assert_eq!(state.lock().unwrap().connection, Connection::Connected);
    assert_eq!(server.job(41).state, JobState::Done("claim-41-1".into()));
    let text = String::from_utf8(buf.0.lock().unwrap().clone()).unwrap();
    let count = |needle: &str| text.lines().filter(|l| l.contains(needle)).count();
    assert_eq!(
        count("INFO") - count("agente en marcha") - count("agente detenido") - count("enviado a la impresora"),
        2,
        "{text}"
    );
    assert_eq!(
        count("el TPV está en mantenimiento; se reintentará sin avisar"),
        1,
        "{text}"
    );
    assert_eq!(count("el TPV ha salido del mantenimiento"), 1, "{text}");
    assert_eq!(count("WARN"), 1, "only the first lost acknowledgement warns: {text}");
    assert_eq!(count("job_loop: sin conexión con el TPV"), 0, "{text}");
}
