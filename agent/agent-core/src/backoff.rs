//! Reconnection backoff (A7): 1, 2, 5, 10, 30 s, then 30 s forever.
use std::time::Duration;

pub const DEFAULT_STEPS: [Duration; 5] = [
    Duration::from_secs(1),
    Duration::from_secs(2),
    Duration::from_secs(5),
    Duration::from_secs(10),
    Duration::from_secs(30),
];

/// While the TPV is in maintenance the agent waits what `Retry-After` says,
/// kept between these bounds, instead of the error backoff.
pub const MAINTENANCE_MIN_WAIT: Duration = Duration::from_secs(30);
pub const MAINTENANCE_MAX_WAIT: Duration = Duration::from_secs(300);
/// When the answer carries no `Retry-After`.
pub const MAINTENANCE_DEFAULT_WAIT: Duration = Duration::from_secs(60);

/// Wait before asking again during maintenance: `Retry-After` (or `default`)
/// clamped to `[min, max]`.
pub fn maintenance_delay(retry_after: Option<Duration>, min: Duration, max: Duration, default: Duration) -> Duration {
    retry_after.unwrap_or(default).max(min).min(max)
}

#[derive(Debug, Clone)]
pub struct Backoff {
    steps: Vec<Duration>,
    index: usize,
}

impl Backoff {
    pub fn new(steps: &[Duration]) -> Self {
        Self {
            steps: steps.to_vec(),
            index: 0,
        }
    }

    /// Delay before the next attempt; advances until the last step.
    pub fn next_delay(&mut self) -> Duration {
        let Some(last) = self.steps.len().checked_sub(1) else {
            return Duration::from_secs(1);
        };
        let i = self.index.min(last);
        self.index = (i + 1).min(last);
        self.steps[i]
    }

    pub fn reset(&mut self) {
        self.index = 0;
    }
}

impl Default for Backoff {
    fn default() -> Self {
        Self::new(&DEFAULT_STEPS)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn steps_are_1_2_5_10_30_then_stay_at_30_and_reset() {
        let mut b = Backoff::default();
        let got: Vec<u64> = (0..7).map(|_| b.next_delay().as_secs()).collect();
        assert_eq!(got, vec![1, 2, 5, 10, 30, 30, 30]);
        b.reset();
        assert_eq!(b.next_delay().as_secs(), 1);
    }

    #[test]
    fn maintenance_waits_follow_retry_after_between_30_s_and_5_min() {
        let wait = |s: Option<u64>| {
            maintenance_delay(
                s.map(Duration::from_secs),
                MAINTENANCE_MIN_WAIT,
                MAINTENANCE_MAX_WAIT,
                MAINTENANCE_DEFAULT_WAIT,
            )
            .as_secs()
        };
        assert_eq!(wait(None), 60);
        assert_eq!(wait(Some(0)), 30);
        assert_eq!(wait(Some(10)), 30);
        assert_eq!(wait(Some(120)), 120);
        assert_eq!(wait(Some(300)), 300);
        assert_eq!(wait(Some(3600)), 300);
    }
}
