# NADI Laravel Bridge Monitoring Contract v1 (Draft)

Status: application metrics, queue, and scheduler baselines implemented; pilot validation remains open  
Target: Bridge RC, Agent RC, and Central ingestion  
Compatibility baseline: Laravel 10 / PHP 8.2 pilot  
Last reviewed: 2026-12-03

## 1. Purpose and normative constraints

This document narrows the existing NADI specifications into a Bridge-to-Agent response contract. It does not replace the Master Architecture or Agent-Side Monitoring Specification.

Normative requirements:
- Operational data is disclosed only after manual application approval, a valid Activation Grant, successful activation acknowledgement, and request authentication.
- Every endpoint remains behind `AuthorizeNadiRequest` and the per-capability `AuthorizeNadiActivation` middleware.
- Queue status uses process inspection and worker heartbeat.
- Scheduler status uses Laravel scheduler heartbeat/events. No task due at the instant of inspection is not evidence that the scheduler is dead.
- Collection is read-only and bounded. It must not restart workers, dispatch business jobs, create cron entries, alter queue drivers, or change application configuration.
- Never expose credentials, connection strings, environment secrets, business payloads, or PII.
- Unsupported or unavailable measurements remain explicit. Never synthesize healthy values.

## 2. Existing transport contract (verified in RC)

Agent requests these private HTTPS paths beneath `/_nadi/v1`:

| Capability | Endpoint |
|---|---|
| Application metrics | `GET /metrics` |
| Database | `GET /database` |
| Queue | `GET /queue` |
| Scheduler | `GET /scheduler` |
| Health | `GET /health` |
| Application information | `GET /info` |
| Application logs | `GET /logs/application` |

Successful Bridge response:

```json
{
    "success": true,
    "data": {}
}
```

Unsupported response is HTTP 501 with the existing error envelope:

```json
{
    "success": false,
    "error": {
        "code": "capability_not_implemented",
        "message": "This monitoring capability is not available in this bridge version.",
        "capability": "queue_monitoring"
    }
}
```

Agent currently accepts HTTP 2xx with `success: true` as available, maps HTTP 501 to unsupported, and limits the response body to 1 MiB. It forwards application metrics to Central stream `application_metrics`, queue data to `queue_metrics`, and scheduler data to `scheduler_metrics`. Queue and scheduler records are emitted only when the endpoint is available and its data object is non-empty. Central currently registers all three stream names under application capability scope.

## 3. Application metrics data object

The Agent adapter expects Bridge `data` to contain timestamp and three sections:

```json
{
    "timestamp": "2026-12-03T00:00:00Z",
    "health": {},
    "info": {},
    "metrics": {}
}
```

The Agent forwards these fields without renaming them into `application_metrics`.

The Bridge implements the following bounded baseline. It contains only runtime facts and the existing installer-managed application identity fields:

| Field | Meaning | Safety constraint |
|---|---|---|
| `health.status` | Bridge endpoint response status (`ok`) | Does not claim database, queue, or scheduler health |
| `health.timestamp` | Observation timestamp | ISO-8601 timestamp |
| `info.application_name` | Installer-managed application display name | No arbitrary configuration |
| `info.environment` | Installer-managed environment label | No environment-variable dump |
| `info.php_version` | PHP runtime version | Version string only |
| `info.laravel_version` | Laravel version | Version string only |
| `metrics.runtime.memory_usage_bytes` | Current PHP memory use | Numeric only |
| `metrics.runtime.memory_peak_bytes` | Peak PHP memory use | Numeric only |
| `metrics.runtime.php_version` | PHP runtime version | Version string only |
| `metrics.runtime.laravel_version` | Laravel version | Version string only |

The `metrics.custom` and `metrics.exceptions` fields remain out of scope until a bounded registration/aggregation contract is agreed. Do not expose request URLs, request bodies, SQL text, stack traces, environment variables, arbitrary config, or user identifiers.

## 4. Queue data object

The Bridge now implements process inspection plus a Laravel queue-loop heartbeat. The response is bounded and contains no process command lines, job payloads, queue contents, credentials, or configured worker counts.

Example:

```json
{
    "observed_at": "2026-12-03T00:00:00Z",
    "status": "available",
    "driver": "redis",
    "process_inspection": {
        "status": "available",
        "source": "linux_procfs",
        "visibility": "runtime_user_visible_processes"
    },
    "workers": {
        "running": 2,
        "heartbeat": {
            "status": "fresh",
            "fresh": 2,
            "stale": 0,
            "missing": 0,
            "latest_at": "2026-12-03T00:00:00+00:00",
            "age_seconds": 4
        }
    }
}
```

Implemented behavior:
- The process inspector reads Linux `/proc` only; it never shells out or executes application-configured commands.
- It recognizes Laravel `queue:work` and Horizon `horizon:work` processes whose Artisan path resolves to this application.
- This process matching is independent of whether Supervisor or systemd owns the worker. It counts only processes visible to the PHP runtime user; restricted `/proc` visibility can therefore limit the result.
- Laravel's queue `Looping` event writes a minimal PID/timestamp heartbeat under `storage/framework/cache/nadi/queue-heartbeats`, only while the queue capability has a valid Activation Grant. Writes are throttled to once per 15 seconds per worker and do not interrupt job execution if storage is unavailable.
- Heartbeat freshness defaults to 180 seconds and expands to twice the worker's configured `--sleep` plus 30 seconds when that is larger.
- The `sync` and `null` queue drivers return HTTP 501 with `queue_driver_unsupported`; the Agent records the capability as unsupported and does not forward queue telemetry. No detected worker for an asynchronous driver is `unknown`, not proof that configured workers are down.
- Process-inspection failure returns HTTP 503. Queue depth and configured worker counts remain out of scope.

## 5. Scheduler data object

The Bridge now observes Laravel's console command lifecycle events for `schedule:run`. The scheduler heartbeat records the invocation start, completion timestamp, and exit code. It does not inspect or expose scheduled command strings, arguments, task payloads, or secrets.

Example:

```json
{
    "observed_at": "2026-12-03T00:00:00Z",
    "status": "available",
    "source": "laravel_console_command_events",
    "heartbeat": {
        "status": "fresh",
        "latest_at": "2026-12-03T00:00:00+00:00",
        "age_seconds": 12,
        "freshness_seconds": 180
    },
    "last_run": {
        "status": "completed",
        "started_at": "2026-12-03T00:00:00Z",
        "finished_at": "2026-12-03T00:00:01Z",
        "exit_code": 0
    }
}
```

Implemented behavior:
- `CommandStarting` and `CommandFinished` events are observed only when the command name is exactly `schedule:run`.
- A fresh invocation with exit code 0 is `available`; a non-zero exit code is `degraded`; a stale last invocation is `unavailable`; no observed invocation is `unknown`.
- The baseline heartbeat freshness threshold is 180 seconds and requires pilot validation against the actual scheduler cadence.
- A scheduler invocation that completes successfully with no due tasks still produces a fresh heartbeat and remains `available`; no due task is not treated as scheduler failure.
- The minimal state is stored under `storage/framework/cache/nadi/scheduler-heartbeat.json`, only while the scheduler capability has a valid Activation Grant.
- The Bridge does not create, inspect, or edit cron entries and does not start, stop, or modify scheduler processes.
- Heartbeat storage errors are isolated from scheduler execution; process-level permission and storage issues remain visible as missing/stale evidence rather than fabricated health.

## 6. Status vocabulary and transport semantics (v1)

The contract distinguishes the HTTP/Agent endpoint result from the status inside a successful Bridge data object:

- HTTP 2xx with `success: true` means the Bridge request was collected successfully. The Agent records the endpoint result as `available`; this does not assert that the monitored subsystem itself is healthy.
- HTTP 501 with `success: false` means the capability or configured driver is unsupported. The Agent records `unsupported` and does not forward a data record for that endpoint.
- HTTP 503 with `success: false` means the Bridge could not safely inspect the source. The Agent records `unavailable` and does not forward a data record for that endpoint.
- The `data.status` field describes the monitored subsystem and is interpreted by Central independently of the HTTP result.

The v1 data-level vocabulary is:

| Status | Meaning |
|---|---|
| `available` | Required evidence is present and fresh |
| `degraded` | Evidence exists, but at least one observed component is unhealthy or stale |
| `unavailable` | The latest known subsystem evidence is stale or unusable |
| `unknown` | The collector cannot establish a reliable subsystem state |

For Queue, `unsupported` is represented by the HTTP 501 endpoint result, not a successful data object. A successful Queue response with `data.status = unknown` is still a valid observation and is forwarded so Central can show that state rather than retaining an older status. Scheduler similarly forwards a successful `unknown` observation when no scheduler invocation has yet been observed.

Central excludes `unknown` observations from the availability denominator. Other recognized data-level states remain observations; only `available` contributes to the successful count. Do not use `healthy` or `running` unless evidence supports that exact claim.

## 7. Limits and privacy

- Respect the Agent's 1 MiB maximum response body.
- Keep collection bounded and low-overhead.
- Bound custom metric names, labels, and cardinality.
- Aggregate exception information; do not send stack traces or request/business payloads.
- Redact secrets and PII before serialization.
- Never return environment values or raw application configuration.
- Preserve existing authentication and activation middleware; do not add a bypass route.

## 8. Compatibility and tests required

Before marking a capability supported:
- Test Laravel 10 / PHP 8.2 pilot baseline.
- Test every additionally claimed Laravel/PHP combination independently.
- Test missing workers, fresh/stale worker heartbeat, unsupported queue driver, and process inspection permission denial.
- Test scheduler with due tasks, no task due at observation, successful event, failed event, stale heartbeat, and missing event support.
- Test empty custom metrics and redaction/cardinality limits.
- Prove all endpoints deny unauthenticated requests and requests without valid activation.
- Verify Agent maps available payloads into existing Central streams and does not emit queue/scheduler records for unsupported/unavailable payloads.
- Verify Central accepts application-scoped records only for the matching acknowledged grant.

## 9. Remaining validation and contract decisions

1. Custom metrics and aggregated exception counters are deferred beyond v1. Revisit only with an explicit registration schema, per-application allowlist, strict label/cardinality and payload bounds, redaction rules, and retention policy.
2. Validate process visibility and worker matching on the pilot host image and its Supervisor/systemd/container process-manager configuration.
3. Validate the 180-second default heartbeat freshness threshold and worker-sleep-derived extension on the pilot.
4. Validate scheduler command-event coverage for the pilot's actual `schedule:run` or `schedule:work` invocation pattern and the 180-second freshness threshold.
5. Queue depth is deferred beyond v1. Queue backends expose different semantics and inspection costs; do not infer or query queue contents in this contract.
6. The v1 distinction between HTTP/Agent endpoint status and Bridge data-level subsystem status is finalized in section 6. Central dashboard availability excludes unknown observations from its denominator.

Application metrics, Queue Monitoring, and Scheduler Monitoring baselines are implemented as described in sections 3, 4, and 5. Bridge CI now covers fixture-worker fresh/stale heartbeat, fail-closed procfs access, scheduler failure/staleness/event filtering, and endpoint Activation Grant gates. Actual Supervisor/systemd/Horizon process visibility, the pilot scheduler invocation pattern, and freshness thresholds still require pilot VM validation.
