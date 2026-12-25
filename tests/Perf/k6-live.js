// k6 load script for the live staging/production sites (docs/VPS-PLAN.md phase 4).
//
//   k6 run tests/Perf/k6-live.js                        # static site pages
//   BASE_URL=https://wp-staging.example.com k6 run tests/Perf/k6-live.js --tag front
//
// What it measures is degradation, not a ceiling: every request must be a 2xx/3xx, and the
// thresholds below name the only failures that matter (a 5xx or a refusal on a different IP).
import http from 'k6/http';
import { check, sleep } from 'k6';

const base = __ENV.BASE_URL || 'https://example.com';

export const options = {
	vus: Number(__ENV.VUS || 5),
	duration: __ENV.DURATION || '20s',
	thresholds: {
		http_req_failed: ['rate<0.01'],
		http_req_duration: ['p(95)<800'],
	},
};

const paths = ['/', '/prices.html', '/terms.html', '/privacy.html'];

export default function () {
	const path = paths[Math.floor(Math.random() * paths.length)];
	const res = http.get(`${base}${path}`);
	check(res, {
		'status is 200 or 304': (r) => r.status === 200 || r.status === 304,
		'no 5xx': (r) => r.status < 500,
	});
	sleep(0.2);
}
