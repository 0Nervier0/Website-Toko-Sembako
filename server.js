'use strict';
const { load } = require('./src/config');
const { openDb } = require('./src/db');
const { ensureAdmin } = require('./src/auth');
const { createApp } = require('./src/app');

const config = load();
const db = openDb(config.dataDir);
ensureAdmin(db, config.adminPassword);
const app = createApp({ db, config });

const server = app.listen(config.port, () => {
  console.log(`Toko Sri Binangkit berjalan di http://localhost:${config.port}`);
  console.log(`Data tersimpan di: ${config.dataDir}`);
});
const stop = () => server.close(() => { db.close(); process.exit(0); });
process.on('SIGINT', stop);
process.on('SIGTERM', stop);
