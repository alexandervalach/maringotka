-- Stage 2: one verified provider observation per attempt, status and source.
CREATE UNIQUE INDEX payment_observations_verified_unique
ON payment_observations (payment_attempt_id, observed_status, source)
WHERE verified_from_api = true;
