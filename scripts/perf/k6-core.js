// Load test for staging (REQ-NFR-003: p95 < 400 ms for core reads at 200 rps). Not run in CI: it needs a staging stack
// with production-like hardware and data. Run: k6 run -e BASE=https://api.staging.<domain>/api/v1 -e WORKER_TOKEN=… \
//   -e ORG=<ulid> -e ORG_TOKEN=… scripts/perf/k6-core.js
import http from 'k6/http'
import { check } from 'k6'

const BASE = __ENV.BASE
const worker = { headers: { Authorization: `Bearer ${__ENV.WORKER_TOKEN}`, 'X-RafGo-Context': 'worker', Accept: 'application/json' } }
const org = { headers: { Authorization: `Bearer ${__ENV.ORG_TOKEN}`, 'X-RafGo-Context': `org:${__ENV.ORG}`, Accept: 'application/json' } }

export const options = {
  scenarios: {
    core_reads: { executor: 'constant-arrival-rate', rate: 200, timeUnit: '1s', duration: '5m', preAllocatedVUs: 100, maxVUs: 400 },
  },
  thresholds: { http_req_duration: ['p(95)<400'], http_req_failed: ['rate<0.01'] },
}

const reads = [
  () => http.get(`${BASE}/tasks/feed`, worker),
  () => http.get(`${BASE}/me/assignments`, worker),
  () => http.get(`${BASE}/me/receivables`, worker),
  () => http.get(`${BASE}/me/notifications`, worker),
  () => http.get(`${BASE}/organizations/${__ENV.ORG}/tasks`, org),
  () => http.get(`${BASE}/organizations/${__ENV.ORG}/receivables`, org),
]

export default function () {
  const res = reads[Math.floor(Math.random() * reads.length)]()
  check(res, { 'status 200': (r) => r.status === 200 })
}
