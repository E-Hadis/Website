import http from 'k6/http';
import { check, sleep } from 'k6';

// Phase 8 stepped load benchmark (TASK-0802 / §12.1): 100 -> 250 -> 500 -> 1000 RPS
export const options = {
    scenarios: {
        stepped_public_read: {
            executor: 'ramping-arrival-rate',
            startRate: 50,
            timeUnit: '1s',
            preAllocatedVUs: 100,
            maxVUs: 1000,
            stages: [
                { duration: '30s', target: 100 },
                { duration: '30s', target: 250 },
                { duration: '30s', target: 500 },
                { duration: '30s', target: 1000 },
                { duration: '15s', target: 0 },
            ],
        },
    },
    thresholds: {
        http_req_failed: ['rate<0.01'],
        'http_req_duration{endpoint:docs}': ['p(95)<20'],
        'http_req_duration{endpoint:sitemap}': ['p(95)<20'],
        'http_req_duration{endpoint:search}': ['p(95)<50'],
        'http_req_duration{endpoint:health}': ['p(95)<15'],
    },
};

const BASE_URL = __ENV.BASE_URL || 'http://127.0.0.1:8000';

export default function () {
    const r1 = http.get(`${BASE_URL}/_health/live`, { tags: { endpoint: 'health' } });
    check(r1, { 'health 200': (r) => r.status === 200 });

    const r2 = http.get(`${BASE_URL}/tr/dokumantasyon/rehber/hadis-agaci`, { tags: { endpoint: 'docs' } });
    check(r2, {
        'docs 200': (r) => r.status === 200,
        'docs has ETag': (r) => Boolean(r.headers['ETag'] || r.headers['Etag']),
    });

    const r3 = http.get(`${BASE_URL}/sitemap.xml`, { tags: { endpoint: 'sitemap' } });
    check(r3, { 'sitemap 200': (r) => r.status === 200 });

    const r4 = http.get(`${BASE_URL}/ar/search/%D8%A7%D9%84%D9%84%D9%87`, { tags: { endpoint: 'search' } });
    check(r4, { 'search 200 or 429': (r) => r.status === 200 || r.status === 429 });

    sleep(0.1);
}
