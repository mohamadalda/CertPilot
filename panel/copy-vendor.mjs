// Salin aset pihak ketiga ke public/vendor supaya panel berjalan tanpa CDN maupun internet.
import { cpSync, mkdirSync, rmSync } from 'node:fs';
const out = 'public/vendor';
rmSync(out, { recursive: true, force: true });
mkdirSync(out + '/fonts', { recursive: true });
for (const [from, to] of [
  ['bootstrap/dist/css/bootstrap.min.css', 'bootstrap.min.css'],
  ['bootstrap/dist/js/bootstrap.bundle.min.js', 'bootstrap.min.js'],
  ['bootstrap-icons/font/bootstrap-icons.min.css', 'bootstrap-icons.min.css'],
  ['bootstrap-icons/font/fonts', 'fonts'],
  ['jquery/dist/jquery.min.js', 'jquery.min.js'],
  ['datatables.net/js/dataTables.min.js', 'dataTables.min.js'],
  ['datatables.net-bs5/js/dataTables.bootstrap5.min.js', 'dataTables.bootstrap5.min.js'],
  ['datatables.net-bs5/css/dataTables.bootstrap5.min.css', 'dataTables.bootstrap5.min.css'],
  ['chart.js/dist/chart.umd.js', 'chart.min.js'],
]) cpSync('node_modules/' + from, `${out}/${to}`, { recursive: true });
