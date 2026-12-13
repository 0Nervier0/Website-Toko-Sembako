'use strict';
/* Toko Sri Binangkit — tampilan depan.
   Semua data (barang, stok, pesanan, admin) berasal dari server lewat /api. Tidak ada lagi localStorage. */

const $ = id => document.getElementById(id);
const escapeHtml = value => String(value ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

let SHOP = { name: 'Toko Sri Binangkit', whatsappNumber: '', shippingFee: 1000, currency: 'id-ID' };
let PRODUCTS = [];
let CATEGORIES = [];
let ORDERS = [];
const cart = new Map();
let selectedCategory = 'Semua';
let adminTab = 'overview';
let adminUnlocked = false;
// Halaman admin hanya dibuka lewat alamat rahasia (ADMIN_PATH); server menandainya dengan meta ini
const IS_ADMIN_PAGE = Boolean(document.querySelector('meta[name="toko-admin"]'));
let lastShopLoad = 0;

const formatPrice = amount => new Intl.NumberFormat(SHOP.currency, { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(amount).replace('Rp', 'Rp ');
// Kemasan (renceng, dus) tidak pernah pre-order: harus ada stoknya
const isPreorder = item => Boolean(!item?.noPreorder && item?.category?.toLocaleLowerCase('id').includes('sayur') && item.stock <= 0);
const totalCount = () => [...cart.values()].reduce((s, n) => s + n, 0);
// Harga yang dibayar: harga diskon bila ada. (Server tetap menghitung ulang saat pesanan dibuat.)
const onSale = p => Boolean(p) && p.discountPrice != null && p.discountPrice < p.price;
const unitPrice = p => (onSale(p) ? p.discountPrice : p.price);
const discountPercent = p => Math.max(1, Math.round((1 - p.discountPrice / p.price) * 100));
const findProduct = id => PRODUCTS.find(p => p.id === id);
const hasVariants = p => Boolean(p?.variants?.length);
// Satuan kemasan (renceng, dus) yang dijual utuh: hanya yang sudah punya harga, dan hanya untuk barang tanpa varian
const sellPacks = p => (p && !hasVariants(p) ? (p.packs || []).filter(k => k.price != null) : []);
// Barang yang perlu dipilih dulu (varian atau satuan) sebelum masuk keranjang
const choosable = p => hasVariants(p) || sellPacks(p).length > 0;
// Kunci keranjang: "idBarang", "idBarang#idVarian", atau "idBarang@idKemasan"
const keyOf = (id, variantId, packId) => `${id}${variantId ? `#${variantId}` : ''}${packId ? `@${packId}` : ''}`;
const splitKey = key => {
  const [rest, k] = String(key).split('@');
  const [id, v] = rest.split('#');
  return { id, variantId: v ? Number(v) : null, packId: k ? Number(k) : null };
};
// Satu baris keranjang: barang + varian/kemasan terpilih dengan harga/stok/satuan yang berlaku.
// per = isi kemasan dalam satuan terkecil; units = stok dalam satuan terkecil; pool = stok yang dipakai bersama
function lineOf(key) {
  const { id, variantId, packId } = splitKey(key);
  const p = findProduct(id);
  if (!p) return null;
  if (variantId) {
    const v = p.variants.find(x => x.id === variantId);
    return v ? { key, p, v, pack: null, name: p.name, unit: v.label, price: v.price, discountPrice: v.discountPrice, stock: v.stock, units: v.stock, per: 1, pool: `v${v.id}`, category: p.category } : null;
  }
  if (hasVariants(p)) return null;
  if (packId) {
    const k = (p.packs || []).find(x => x.id === packId);
    if (!k) return null;
    return { key, p, v: null, pack: k, name: p.name, unit: k.label, price: k.price ?? 0, discountPrice: null, stock: Math.floor(Math.max(0, p.stock) / k.qty), units: p.stock, per: k.qty, pool: `p${p.id}`, category: p.category, noPreorder: true, priced: k.price != null };
  }
  return { key, p, v: null, pack: null, name: p.name, unit: p.unit, price: p.price, discountPrice: p.discountPrice, stock: p.stock, units: p.stock, per: 1, pool: `p${p.id}`, category: p.category };
}
// Jumlah maksimal baris ini di sebuah keranjang (cart / kasir): satuan dan kemasan memakai stok yang sama.
// strict = kasir toko: tidak ada pre-order, barang harus benar-benar ada di stok
function lineRoom(l, map, strict = false) {
  if (!l) return 0;
  if (!strict && isPreorder(l)) return 99;
  let used = 0;
  for (const [key, n] of map) {
    if (key === l.key) continue;
    const o = lineOf(key);
    if (o && o.pool === l.pool && (strict || !isPreorder(o))) used += n * o.per;
  }
  return Math.max(0, Math.floor((l.units - used) / l.per));
}
const packText = k => `${k.label} isi ${k.qty}`;
// "24 bungkus" untuk satuan "per bungkus", "12 × 1 liter" untuk satuan "1 liter"
function countOf(n, unit) {
  const u = String(unit || '').replace(/^per\s+/i, '').trim();
  return !u ? String(n) : /^[\d½¼¾]/.test(u) ? `${n} × ${u}` : `${n} ${u}`;
}
// Nama barang di daftar pesanan: kemasan ditulis lengkap, mis. "Mi instan (Renceng)"
const itemName = i => (i.packId ? `${i.name} (${i.unit})` : i.name);
const subtotal = () => [...cart.entries()].reduce((s, [key, n]) => { const l = lineOf(key); return s + (l ? unitPrice(l) * n : 0); }, 0);
const cartHasPreorder = () => [...cart.keys()].some(key => isPreorder(lineOf(key)));
const cartQtyOfProduct = id => [...cart.entries()].reduce((s, [key, n]) => s + (splitKey(key).id === id ? n : 0), 0);

/* ---------- Waktu (selalu WIB, apa pun zona waktu perangkat) ---------- */
const wibFormat = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Jakarta', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
function wib(date = new Date()) {
  const p = Object.fromEntries(wibFormat.formatToParts(date).map(x => [x.type, x.value]));
  return { date: `${p.year}-${p.month}-${p.day}`, hour: Number(p.hour), minute: Number(p.minute) };
}
function addDays(dateStr, n) {
  const d = new Date(`${dateStr}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() + n);
  return d.toISOString().slice(0, 10);
}
const localDateString = date => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;

/* ---------- Komunikasi dengan server ---------- */
async function api(path, { method = 'GET', body } = {}) {
  const opts = { method, headers: {}, credentials: 'same-origin' };
  if (method !== 'GET') opts.headers['X-Requested-With'] = 'fetch';
  if (body !== undefined) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
  let res;
  try { res = await fetch(`/api${path}`, opts); }
  catch { throw Object.assign(new Error('Tidak dapat terhubung ke server. Periksa koneksi internet lalu coba lagi.'), { network: true }); }
  let data = null;
  try { data = await res.json(); } catch { /* bukan JSON */ }
  if (!res.ok) throw Object.assign(new Error(data?.error || 'Terjadi kesalahan. Coba lagi.'), { status: res.status });
  return data;
}

// Panggilan admin: bila sesi berakhir, kembali ke layar masuk
async function adminCall(path, options) {
  try { return await api(`/admin${path}`, options); }
  catch (err) {
    if (err.status === 401) { adminUnlocked = false; ORDERS = []; renderAdmin(); }
    throw err;
  }
}

async function loadShop() {
  const data = await api('/shop');
  SHOP = data.shop;
  PRODUCTS = data.products;
  CATEGORIES = data.categories;
  lastShopLoad = Date.now();
  document.title = `${SHOP.name} — Belanja kebutuhan harian`;
}

// Sinkronkan keranjang dengan stok terbaru
function reconcileCart() {
  let changed = false;
  for (const [key, qty] of [...cart.entries()]) {
    const l = lineOf(key);
    if (!l) { cart.delete(key); changed = true; continue; }
    const room = Math.min(99, lineRoom(l, cart));
    if (!isPreorder(l) && qty > room) {
      changed = true;
      if (room <= 0) cart.delete(key); else cart.set(key, room);
    }
  }
  return changed;
}

async function refreshShop() {
  await loadShop();
  reconcileCart();
  if (selectedCategory !== 'Semua' && !CATEGORIES.includes(selectedCategory)) selectedCategory = 'Semua';
  renderCategories(); renderProducts(); renderCart(); renderProfile(); refreshDetail();
}

/* ---------- Katalog ---------- */
function renderCategories() {
  const saleCount = PRODUCTS.filter(onSale).length;
  if (selectedCategory === 'Diskon' && !saleCount) selectedCategory = 'Semua';
  $('categoryRow').innerHTML = `<button class="category ${selectedCategory === 'Semua' ? 'active' : ''}" data-category="Semua">Semua <span>${PRODUCTS.length}</span></button>` +
    (saleCount ? `<button class="category category-sale ${selectedCategory === 'Diskon' ? 'active' : ''}" data-category="Diskon">Diskon <span>${saleCount}</span></button>` : '') +
    CATEGORIES.map(cat => `<button class="category ${selectedCategory === cat ? 'active' : ''}" data-category="${escapeHtml(cat)}">${escapeHtml(cat)}${cat === 'Sayur pre-order' ? ' <span class="fresh-dot"></span>' : ''}</button>`).join('');
}

const PAGE_SIZE = 30;
let shopPage = 1, pageFilterKey = '';

// Nomor halaman dengan elipsis: 1 2 3 … 10
function pageNumbers(current, total) {
  if (total <= 7) return Array.from({ length: total }, (_, i) => i + 1);
  const set = new Set([1, 2, total - 1, total, current - 1, current, current + 1]);
  if (current <= 3) { set.add(3); set.add(4); }
  if (current >= total - 2) { set.add(total - 2); set.add(total - 3); }
  const nums = [...set].filter(n => n >= 1 && n <= total).sort((a, b) => a - b);
  const out = [];
  nums.forEach((n, i) => { if (i && n - nums[i - 1] > 1) out.push('…'); out.push(n); });
  return out;
}

function renderPager(total) {
  const nav = $('pager');
  if (!nav) return;
  nav.hidden = total <= 1;
  if (total <= 1) { nav.innerHTML = ''; return; }
  nav.innerHTML = `<button type="button" class="pager-btn pager-edge" data-page="${shopPage - 1}" ${shopPage === 1 ? 'disabled' : ''} aria-label="Halaman sebelumnya"><span aria-hidden="true">‹</span> <span class="pager-word">Sebelumnya</span></button>`
    + pageNumbers(shopPage, total).map(n => n === '…'
      ? '<span class="pager-gap" aria-hidden="true">…</span>'
      : `<button type="button" class="pager-btn pager-num${n === shopPage ? ' active' : ''}" data-page="${n}" ${n === shopPage ? 'aria-current="page"' : ''} aria-label="Halaman ${n}">${n}</button>`).join('')
    + `<button type="button" class="pager-btn pager-edge" data-page="${shopPage + 1}" ${shopPage === total ? 'disabled' : ''} aria-label="Halaman berikutnya"><span class="pager-word">Berikutnya</span> <span aria-hidden="true">›</span></button>`;
}

document.addEventListener('click', e => {
  const b = e.target.closest('#pager [data-page]');
  if (!b || b.disabled) return;
  shopPage = Number(b.dataset.page);
  renderProducts();
  $('listTitle').scrollIntoView({ behavior: 'smooth', block: 'start' });
});

function renderProducts() {
  const term = $('searchInput').value.trim().toLocaleLowerCase('id');
  const inCategory = p => selectedCategory === 'Semua' || (selectedCategory === 'Diskon' ? onSale(p) : p.category === selectedCategory);
  const visible = PRODUCTS.filter(p => inCategory(p) && (!term || p.name.toLocaleLowerCase('id').includes(term)));
  // Halaman kembali ke 1 bila kategori/pencarian berubah; lain-lain (mis. tambah keranjang) tetap di halaman yang sama
  const filterKey = `${selectedCategory}|${term}`;
  if (filterKey !== pageFilterKey) { pageFilterKey = filterKey; shopPage = 1; }
  const pageCount = Math.max(1, Math.ceil(visible.length / PAGE_SIZE));
  shopPage = Math.min(Math.max(1, shopPage), pageCount);
  const pageItems = visible.slice((shopPage - 1) * PAGE_SIZE, shopPage * PAGE_SIZE);
  $('productGrid').innerHTML = pageItems.map(p => {
    const multi = choosable(p), packs = sellPacks(p);
    const qty = multi ? 0 : (cart.get(p.id) || 0), preorder = isPreorder(p), available = p.stock > 0;
    const stockText = available
      ? (p.category.toLocaleLowerCase('id').includes('sayur') ? `Stok ${p.stock} · bisa kirim instan` : `Stok tersedia: ${p.stock}`)
      : preorder ? 'Stok 0 · pre-order, kirim mulai besok' : 'Stok habis';
    const stockClass = available ? 'in-stock' : preorder ? 'preorder-stock' : 'out-stock';
    const image = p.image ? `<img class="product-photo" src="${escapeHtml(p.image)}" alt="${escapeHtml(p.name)}" loading="lazy">` : `<span class="product-emoji">${escapeHtml(p.emoji || '▧')}</span>`;
    const color = /^#[0-9a-f]{6}$/i.test(p.color) ? p.color : '#eef0e8';
    const inCartTotal = multi ? cartQtyOfProduct(p.id) : 0;
    const control = multi
      ? `<button class="add-button choose-button ${inCartTotal ? 'has-qty' : ''}" data-open="${escapeHtml(p.id)}" aria-label="Pilih ${hasVariants(p) ? 'varian' : 'satuan'} ${escapeHtml(p.name)}" ${!available && !preorder ? 'disabled' : ''}>${inCartTotal ? `Pilih · ${inCartTotal}` : 'Pilih'}</button>`
      : qty
      ? `<span class="card-qty"><button data-action="minus" data-id="${escapeHtml(p.id)}" aria-label="Kurangi">−</button>${qty}<button data-action="plus" data-id="${escapeHtml(p.id)}" aria-label="Tambah" ${available && qty >= lineRoom(lineOf(p.id), cart) ? 'disabled' : ''}>+</button></span>`
      : `<button class="add-button ${preorder ? 'preorder-add' : ''}" data-action="plus" data-id="${escapeHtml(p.id)}" aria-label="${preorder ? `Pesan ${escapeHtml(p.name)} untuk besok` : `Tambah ${escapeHtml(p.name)}`}" ${!available && !preorder ? 'disabled' : ''}>${preorder ? 'Pesan besok' : '+'}</button>`;
    const sale = onSale(p);
    const from = hasVariants(p) && p.variants.length > 1 && new Set(p.variants.map(v => v.discountPrice ?? v.price)).size > 1 ? '<span class="price-from">mulai</span>' : '';
    const priceHtml = sale
      ? `<span class="price-box price-box-sale">${from}<span class="product-price price-sale">${formatPrice(p.discountPrice)}</span><span class="price-old">${formatPrice(p.price)}</span></span>`
      : `<span class="price-box">${from}<span class="product-price">${formatPrice(p.price)}</span></span>`;
    return `<article class="product-card${sale ? ' is-sale' : ''}" data-open="${escapeHtml(p.id)}" tabindex="0" aria-label="Lihat detail ${escapeHtml(p.name)}"><div class="product-visual" style="background:${color}">${p.tag ? `<span class="product-tag">${escapeHtml(p.tag)}</span>` : ''}${sale ? `<span class="sale-badge">DISKON ${discountPercent(p)}%</span>` : ''}${image}</div><div class="product-info"><p class="product-name">${escapeHtml(p.name)}</p><span class="product-unit">${hasVariants(p) ? escapeHtml(p.variants.map(v => v.label).join(' · ')) : escapeHtml([p.unit, ...packs.map(k => k.label)].join(' · '))}</span><span class="stock-label ${stockClass}">${stockText}</span><div class="product-bottom">${priceHtml}${control}</div></div></article>`;
  }).join('');
  $('emptyState').hidden = visible.length > 0 || PRODUCTS.length === 0;
  renderPager(pageCount);
  $('listTitle').textContent = selectedCategory === 'Semua' ? 'Pilihan untukmu' : selectedCategory === 'Diskon' ? 'Sedang diskon' : selectedCategory;
}

function renderCart() {
  const count = totalCount();
  $('cartCount').textContent = count;
  $('cartHeaderCount').textContent = `(${count})`;
  $('cartItems').innerHTML = count
    ? [...cart.entries()].map(([id, qty]) => {
        const p = lineOf(id);
        if (!p) return '';
        return `<div class="cart-line"><div><strong>${escapeHtml(p.name)}</strong><small>${onSale(p) ? `<s class="price-old">${formatPrice(p.price)}</s> <span class="cart-sale">${formatPrice(p.discountPrice)}</span>` : formatPrice(p.price)} · ${escapeHtml(p.pack ? `${p.pack.label} isi ${countOf(p.pack.qty, p.p.unit)}` : p.unit)}</small><div class="cart-controls"><button data-action="minus" data-id="${escapeHtml(id)}" aria-label="Kurangi">−</button><span>${qty}</span><button data-action="plus" data-id="${escapeHtml(id)}" aria-label="Tambah">+</button></div></div><div class="cart-line-right"><b>${formatPrice(unitPrice(p) * qty)}</b></div></div>`;
      }).join('')
    : '<div class="cart-empty"><div class="empty-basket">▱</div><b>Keranjang masih kosong</b><span>Yuk, pilih kebutuhanmu dulu.</span></div>';
  $('cartSummary').hidden = count === 0;
  $('subtotalValue').textContent = formatPrice(subtotal());
  $('grandTotalValue').textContent = formatPrice(subtotal() + SHOP.shippingFee);
  $('dialogTotal').textContent = formatPrice(subtotal() + SHOP.shippingFee);
}

function updateCart(id, delta) {
  const p = lineOf(id);
  if (!p) return;
  const next = (cart.get(id) || 0) + delta;
  if (delta > 0 && !isPreorder(p) && next > lineRoom(p, cart)) return;
  if (delta > 0 && next > 99) return;
  if (next <= 0) cart.delete(id); else cart.set(id, next);
  renderProducts(); renderCart(); refreshDetail();
}

document.addEventListener('click', e => {
  const button = e.target.closest('[data-action]');
  if (button) { updateCart(button.dataset.id, button.dataset.action === 'plus' ? 1 : -1); return; }
  // Klik kartu barang (di luar tombol +/−) membuka detail barang
  const opener = e.target.closest('[data-open]');
  if (opener && opener.closest('#productGrid') && (opener.tagName === 'BUTTON' || !e.target.closest('button'))) { openDetail(opener.dataset.open); return; }
  if (e.target.closest('#retryLoad')) init();
});
$('categoryRow').addEventListener('click', e => {
  const button = e.target.closest('[data-category]');
  if (!button) return;
  selectedCategory = button.dataset.category;
  renderCategories(); renderProducts();
});
$('searchInput').addEventListener('input', renderProducts);
$('cartJump').addEventListener('click', () => $('cartPanel').scrollIntoView({ behavior: 'smooth', block: 'center' }));
$('vegLink').addEventListener('click', () => { selectedCategory = 'Sayur pre-order'; renderCategories(); renderProducts(); });


/* ---------- Detail barang ---------- */
const detail = { id: null, variantId: null, packId: null, qty: 1 };

function detailLine() {
  const p = findProduct(detail.id);
  if (!p) return null;
  if (hasVariants(p)) return detail.variantId ? lineOf(keyOf(p.id, detail.variantId)) : null;
  return lineOf(keyOf(p.id, null, detail.packId));
}

function openDetail(id) {
  const p = findProduct(id);
  if (!p) return;
  detail.id = id; detail.qty = 1; detail.packId = null;
  if (hasVariants(p)) {
    const pick = p.variants.find(v => v.stock > 0) || p.variants[0];
    detail.variantId = pick.id;
  } else detail.variantId = null;
  renderDetail();
  const d = $('productDialog');
  if (!d.open) d.showModal();
}

function refreshDetail() {
  const d = $('productDialog');
  if (!d || !d.open) return;
  const p = findProduct(detail.id);
  if (!p) { d.close(); return; }
  if (hasVariants(p) && !p.variants.some(v => v.id === detail.variantId)) detail.variantId = p.variants[0].id;
  if (detail.packId && !sellPacks(p).some(k => k.id === detail.packId)) detail.packId = null;
  renderDetail();
}

function detailMaxQty(l) {
  if (!l) return 0;
  if (isPreorder(l)) return 99;
  const inCart = cart.get(l.key) || 0;
  return Math.max(0, Math.min(99, lineRoom(l, cart)) - inCart);
}

function renderDetail() {
  const d = $('productDialog');
  const p = findProduct(detail.id);
  if (!p) return;
  const l = detailLine();
  const multi = hasVariants(p), packs = sellPacks(p);
  const sale = l ? onSale(l) : onSale(p);
  const color = /^#[0-9a-f]{6}$/i.test(p.color) ? p.color : '#eef0e8';
  const visual = p.image
    ? `<img class="detail-photo" src="${escapeHtml(p.image)}" alt="${escapeHtml(p.name)}">`
    : `<span class="detail-emoji">${escapeHtml(p.emoji || '▧')}</span>`;
  const shown = l || p;
  const preorder = l ? isPreorder(l) : false;
  const available = l ? l.stock > 0 : false;
  const stockText = !l ? 'Pilih varian terlebih dahulu'
    : available && l.pack ? `Stok tersedia: ${l.stock} ${l.unit} (isi ${countOf(l.per, p.unit)})`
    : available ? (p.category.toLocaleLowerCase('id').includes('sayur') ? `Stok ${l.stock} · bisa kirim instan` : `Stok tersedia: ${l.stock}`)
    : preorder ? 'Stok 0 · pre-order, kirim mulai besok' : 'Stok habis';
  const stockClass = available ? 'in-stock' : preorder ? 'preorder-stock' : 'out-stock';
  const maxQty = detailMaxQty(l);
  if (detail.qty > Math.max(1, maxQty)) detail.qty = Math.max(1, maxQty);
  const unit = unitPrice(shown);
  const inCart = l ? (cart.get(l.key) || 0) : 0;
  const canAdd = l && (preorder || maxQty > 0);
  const variantHtml = multi ? `<div class="detail-block"><span class="detail-label">Pilih varian</span><div class="variant-chips" role="radiogroup" aria-label="Varian">${p.variants.map(v => {
      const vl = v.stock <= 0 && !isPreorder({ category: p.category, stock: v.stock });
      const active = v.id === detail.variantId;
      const vsale = v.discountPrice != null && v.discountPrice < v.price;
      return `<button type="button" role="radio" aria-checked="${active}" class="variant-chip${active ? ' active' : ''}${vl ? ' is-out' : ''}" data-variant="${v.id}"><b>${escapeHtml(v.label)}</b><small>${formatPrice(vsale ? v.discountPrice : v.price)}${vl ? ' · habis' : ''}</small></button>`;
    }).join('')}</div></div>` : packs.length ? `<div class="detail-block"><span class="detail-label">Pilih satuan</span><div class="variant-chips" role="radiogroup" aria-label="Satuan">${[null, ...packs].map(k => {
      const out = k ? Math.floor(Math.max(0, p.stock) / k.qty) <= 0 : p.stock <= 0 && !isPreorder(p);
      const active = (k?.id ?? null) === detail.packId;
      const price = k ? k.price : unitPrice(p);
      return `<button type="button" role="radio" aria-checked="${active}" class="variant-chip${active ? ' active' : ''}${out ? ' is-out' : ''}" data-pack="${k ? k.id : 0}"><b>${escapeHtml(k ? k.label : p.unit)}</b><small>${formatPrice(price)}${k ? ` · isi ${k.qty}` : ''}${out ? ' · habis' : ''}</small></button>`;
    }).join('')}</div></div>` : `<p class="detail-unit">${escapeHtml(p.unit)}</p>`;
  const priceHtml = sale
    ? `<span class="product-price price-sale detail-price">${formatPrice(shown.discountPrice)}</span><span class="price-old">${formatPrice(shown.price)}</span><span class="detail-save">Hemat ${formatPrice(shown.price - shown.discountPrice)}</span>`
    : `<span class="product-price detail-price">${formatPrice(shown.price)}</span>`;
  d.innerHTML = `<div class="detail-card">
    <button type="button" class="close-dialog detail-close" id="closeDetail" aria-label="Tutup">×</button>
    <div class="detail-visual" style="background:${color}">${p.tag ? `<span class="product-tag">${escapeHtml(p.tag)}</span>` : ''}${sale ? `<span class="sale-badge">DISKON ${discountPercent(shown)}%</span>` : ''}${visual}</div>
    <div class="detail-body">
      <span class="detail-cat">${escapeHtml(p.category)}</span>
      <h2 class="detail-name">${escapeHtml(p.name)}</h2>
      ${p.description ? `<p class="detail-desc">${escapeHtml(p.description)}</p>` : ''}
      ${variantHtml}
      <div class="detail-price-row">${priceHtml}</div>
      <span class="stock-label ${stockClass} detail-stock">${stockText}${inCart ? ` · ${inCart} sudah di keranjang` : ''}</span>
      <div class="detail-buy">
        <span class="card-qty detail-qty"><button type="button" data-dqty="-1" aria-label="Kurangi" ${detail.qty <= 1 ? 'disabled' : ''}>−</button><span aria-live="polite">${detail.qty}</span><button type="button" data-dqty="1" aria-label="Tambah" ${!canAdd || (!preorder && detail.qty >= maxQty) || detail.qty >= 99 ? 'disabled' : ''}>+</button></span>
        <button type="button" class="button button-dark detail-add" id="detailAdd" ${canAdd ? '' : 'disabled'}>${canAdd ? `${preorder ? 'Pesan untuk besok' : 'Tambah ke keranjang'} · ${formatPrice(unit * detail.qty)}` : (l && available ? 'Sudah maksimal di keranjang' : 'Tidak tersedia')}</button>
      </div>
    </div></div>`;
}

document.addEventListener('click', e => {
  const d = $('productDialog');
  if (!d || !d.open || !d.contains(e.target) && e.target !== d) return;
  if (e.target === d) { d.close(); return; } // klik latar gelap
  if (e.target.closest('#closeDetail')) { d.close(); return; }
  const chip = e.target.closest('[data-variant]');
  if (chip) { detail.variantId = Number(chip.dataset.variant); detail.qty = 1; renderDetail(); return; }
  const packChip = e.target.closest('[data-pack]');
  if (packChip) { detail.packId = Number(packChip.dataset.pack) || null; detail.qty = 1; renderDetail(); return; }
  const q = e.target.closest('[data-dqty]');
  if (q) { detail.qty = Math.max(1, detail.qty + Number(q.dataset.dqty)); renderDetail(); return; }
  if (e.target.closest('#detailAdd')) {
    const l = detailLine();
    if (!l) return;
    const next = (cart.get(l.key) || 0) + detail.qty;
    if (!isPreorder(l) && next > lineRoom(l, cart)) return;
    cart.set(l.key, Math.min(99, next));
    renderProducts(); renderCart();
    d.close();
    $('cartJump').classList.add('bump'); setTimeout(() => $('cartJump').classList.remove('bump'), 600);
  }
});
document.addEventListener('keydown', e => {
  if (e.key !== 'Enter' && e.key !== ' ') return;
  const card = e.target.closest?.('#productGrid .product-card');
  if (card && e.target === card) { e.preventDefault(); openDetail(card.dataset.open); }
});

/* ---------- Pemesanan ---------- */
const form = $('checkoutForm'), dialog = $('checkoutDialog');
const dateInput = form.elements.date, timeSelect = form.elements.time;
let submitting = false;

function updateTimes() {
  const preorder = cartHasPreorder();
  const today = wib().date;
  const minDate = preorder ? addDays(today, 1) : today;
  const plus1 = wib(new Date(Date.now() + 3600_000));
  let earliestDate = plus1.date, earliestHour = plus1.minute > 0 ? plus1.hour + 1 : plus1.hour;
  if (earliestHour >= 24) { earliestDate = addDays(earliestDate, 1); earliestHour = 0; }
  if (!dateInput.value || dateInput.value < minDate) dateInput.value = minDate;
  const chosen = dateInput.value;
  let first = 7;
  if (chosen === earliestDate) first = Math.max(7, earliestHour);
  else if (chosen < earliestDate) first = 22;
  if (preorder && chosen <= today) first = 22;
  timeSelect.innerHTML = '';
  for (let hour = first; hour <= 21; hour++) {
    const option = document.createElement('option');
    option.value = `${String(hour).padStart(2, '0')}:00`;
    option.textContent = `${String(hour).padStart(2, '0')}.00${hour === 21 ? ' · batas akhir' : ''}`;
    timeSelect.append(option);
  }
  if (!timeSelect.options.length) {
    const option = document.createElement('option');
    option.value = '';
    option.textContent = preorder ? 'Pre-order sayur mulai besok' : 'Tidak ada jadwal tersisa hari ini';
    timeSelect.append(option);
  }
  dateInput.min = minDate;
  dateInput.max = addDays(today, 30);
}

function syncDelivery() {
  const now = wib();
  const instantAvailable = now.hour >= 7 && now.hour < 21;
  const preorderInCart = cartHasPreorder();
  const instantRadio = form.querySelector('input[name="delivery"][value="instant"]');
  instantRadio.disabled = !instantAvailable || preorderInCart;
  if ((preorderInCart || !instantAvailable) && form.elements.delivery.value !== 'scheduled') form.elements.delivery.value = 'scheduled';
  const scheduled = form.elements.delivery.value === 'scheduled';
  $('dateField').hidden = !scheduled;
  $('timeField').hidden = !scheduled;
  dateInput.required = scheduled;
  timeSelect.required = scheduled;
  document.querySelectorAll('.delivery-option').forEach(label => {
    const radio = label.querySelector('input');
    const blocked = radio.value === 'instant' && (!instantAvailable || preorderInCart);
    label.style.opacity = blocked ? '.45' : '1';
    label.style.pointerEvents = blocked ? 'none' : 'auto';
    label.querySelector('small').textContent =
      radio.value === 'instant' && !instantAvailable ? 'Tersedia pukul 07.00–21.00'
      : radio.value === 'instant' && preorderInCart ? 'Stok sayur kosong · kirim mulai besok'
      : radio.value === 'instant' ? '07.00–21.00 · stok tersedia'
      : '07.00–21.00 · min. 1 jam ke depan';
  });
  if (scheduled) updateTimes();
  $('formError').textContent = preorderInCart ? 'Sayur tanpa stok merupakan pre-order dan paling cepat dikirim besok.' : '';
}

function resetCheckoutView() {
  $('checkoutBody').hidden = false;
  $('orderResult').hidden = true;
  $('orderResult').innerHTML = '';
}

$('checkoutTrigger').addEventListener('click', () => { resetCheckoutView(); syncDelivery(); dialog.showModal(); });
$('closeDialog').addEventListener('click', () => dialog.close());
form.elements.delivery.forEach(r => r.addEventListener('change', syncDelivery));
dateInput.addEventListener('change', updateTimes);

function showOrderSuccess(result) {
  const { order, whatsapp } = result;
  const url = whatsapp.number ? `https://wa.me/${whatsapp.number}?text=${encodeURIComponent(whatsapp.text)}` : '';
  $('checkoutBody').hidden = true;
  const box = $('orderResult');
  box.hidden = false;
  box.innerHTML = `<div class="result-check">✓</div><h3>Pesanan dicatat</h3>
    <p>Terima kasih, ${escapeHtml(order.customer.name)}. Pesananmu sudah masuk ke warung.</p>
    <div class="result-id">${escapeHtml(order.id)}</div>
    <p>Simpan ID ini untuk mengecek status pesanan.</p>
    <p><b>Total ${formatPrice(order.total)}</b> · ${escapeHtml(order.delivery)}</p>
    ${url ? '<p>Satu langkah lagi: kirim rincian pesanan lewat WhatsApp agar warung segera mengonfirmasi.</p>' : '<p>Warung akan menghubungi nomor HP-mu untuk konfirmasi.</p>'}
    <div class="result-actions">${url ? `<a class="button button-dark" id="waLink" href="${escapeHtml(url)}" target="_blank" rel="noopener">Kirim via WhatsApp <span>→</span></a>` : ''}<button type="button" class="button button-ghost" id="closeResult">Tutup</button></div>`;
  $('closeResult').addEventListener('click', () => dialog.close());
  if (url) { try { window.open(url, '_blank', 'noopener'); } catch { /* pop-up diblokir: tombol di atas tetap tersedia */ } }
}

form.addEventListener('submit', async e => {
  e.preventDefault();
  if (submitting || !cart.size) return;
  const data = new FormData(form);
  const scheduled = data.get('delivery') === 'scheduled';
  const err = $('formError');

  if (cartHasPreorder() && !scheduled) { err.textContent = 'Sayur pre-order hanya tersedia untuk pengiriman terjadwal.'; return; }
  if (scheduled && !data.get('time')) { err.textContent = 'Pilih waktu pengantaran terlebih dahulu.'; updateTimes(); return; }

  const payload = {
    customer: { name: String(data.get('name')).trim(), phone: String(data.get('phone')).trim(), address: String(data.get('address')).trim() },
    delivery: scheduled ? { type: 'scheduled', date: data.get('date'), time: data.get('time') } : { type: 'instant' },
    payment: data.get('payment'),
    note: String(data.get('note') || '').trim(),
    items: [...cart.entries()].map(([key, qty]) => { const { id, variantId, packId } = splitKey(key); return { id, qty, ...(variantId ? { variantId } : {}), ...(packId ? { packId } : {}) }; }),
  };

  const submit = form.querySelector('button[type="submit"]');
  const label = submit.innerHTML;
  submitting = true; submit.disabled = true; submit.setAttribute('aria-busy', 'true'); submit.textContent = 'Mengirim pesanan…'; err.textContent = '';
  try {
    const result = await api('/orders', { method: 'POST', body: payload });
    cart.clear();
    form.reset(); // nama/alamat tidak disimpan di perangkat bersama
    showOrderSuccess(result);
    refreshShop().catch(() => {});
  } catch (error) {
    err.textContent = error.message;
    if (error.status === 409 || error.status === 400) refreshShop().catch(() => {});
  } finally {
    submitting = false; submit.disabled = false; submit.removeAttribute('aria-busy'); submit.innerHTML = label;
  }
});

/* ---------- Cek status pesanan ---------- */
const statusDialog = $('statusDialog');
$('openStatus').addEventListener('click', () => { statusDialog.showModal(); $('statusResult').innerHTML = ''; });
$('closeStatus').addEventListener('click', () => statusDialog.close());
$('statusForm').addEventListener('submit', async e => {
  e.preventDefault();
  const data = new FormData(e.currentTarget);
  const out = $('statusResult');
  out.innerHTML = '<div class="status-result">Mencari pesanan…</div>';
  try {
    const { order } = await api('/orders/status', { method: 'POST', body: { orderId: String(data.get('orderId')).trim(), phone: String(data.get('phone')).trim() } });
    const states = {
      pending: ['Menunggu konfirmasi', 'Warung sedang memeriksa pesananmu.'],
      paid: ['Selesai & lunas', 'Pesanan sudah ditandai selesai oleh warung.'],
      cancelled: ['Dibatalkan', 'Hubungi warung melalui WhatsApp jika perlu bantuan.'],
    };
    const [title, detail] = states[order.status] || states.pending;
    out.innerHTML = `<section class="status-result"><div class="status-result-top"><span class="status-check">${order.status === 'paid' ? '✓' : order.status === 'cancelled' ? '×' : '◷'}</span><div><small>${escapeHtml(order.id)}</small><b>${title}</b></div></div><p>${detail}</p><div class="status-result-row"><span>Pesanan</span><b>${order.items.map(i => `${escapeHtml(itemName(i))} × ${i.qty}`).join(', ')}</b></div><div class="status-result-row"><span>Pengantaran</span><b>${escapeHtml(order.delivery)}</b></div><div class="status-result-row"><span>Total termasuk ongkir</span><b>${formatPrice(order.total)}</b></div><small class="status-created">Dipesan ${new Date(order.createdAt).toLocaleString('id-ID')}</small></section>`;
  } catch (error) {
    out.innerHTML = `<div class="status-result not-found">${escapeHtml(error.message)}</div>`;
  }
});

/* ---------- Laporan ---------- */
const orderDate = order => new Date(order.confirmedAt || order.createdAt);
const isPaid = order => order.status === 'paid';
const isStoreSale = order => order.channel === 'store';
const channelLabel = order => (isStoreSale(order) ? 'Toko' : 'Online');
const incomeToday = () => { const today = wib().date; return ORDERS.filter(o => isPaid(o) && wib(orderDate(o)).date === today).reduce((s, o) => s + o.total, 0); };
const incomeMonth = () => { const month = wib().date.slice(0, 7); return ORDERS.filter(o => isPaid(o) && wib(orderDate(o)).date.slice(0, 7) === month).reduce((s, o) => s + o.total, 0); };

// Cegah "formula injection" saat CSV dibuka di Excel (nama/alamat berasal dari pembeli)
const csvCell = x => {
  let s = String(x ?? '');
  if (/^[=+\-@\t\r]/.test(s)) s = `'${s}`;
  return `"${s.replaceAll('"', '""')}"`;
};

function exportCsv() {
  const rows = [['ID Pesanan', 'Tanggal', 'Saluran', 'Pelanggan', 'Nomor', 'Alamat', 'Rincian', 'Pembayaran', 'Status', 'Subtotal barang', 'Ongkir', 'Total']];
  ORDERS.forEach(o => rows.push([o.id, new Date(o.createdAt).toLocaleString('id-ID'), channelLabel(o), o.customer.name, o.customer.phone, o.customer.address, o.items.map(i => `${itemName(i)} x${i.qty}`).join(' | '), o.payment, o.status, o.subtotal, o.shipping, o.total]));
  rows.push([], ['Ringkasan pendapatan'], ['Hari ini', incomeToday()], ['Bulan ini', incomeMonth()]);
  const csv = '\uFEFF' + rows.map(row => row.map(csvCell).join(';')).join('\r\n');
  const blob = new Blob([csv], { type: 'text/csv;charset=utf-8' }), url = URL.createObjectURL(blob), a = document.createElement('a');
  a.href = url; a.download = `laporan-warung-${localDateString(new Date())}.csv`; a.click();
  URL.revokeObjectURL(url);
}

function exportPdf() {
  const paid = ORDERS.filter(isPaid);
  const body = paid.map(o => `<tr><td>${escapeHtml(o.id)}</td><td>${escapeHtml(orderDate(o).toLocaleString('id-ID'))}</td><td>${channelLabel(o)}</td><td>${escapeHtml(o.customer.name)}</td><td>${escapeHtml(o.items.map(i => `${itemName(i)} × ${i.qty}`).join(', '))}</td><td>${formatPrice(o.total)}</td></tr>`).join('') || '<tr><td colspan="6">Belum ada transaksi lunas.</td></tr>';
  const win = window.open('', '_blank');
  if (!win) { alert('Izinkan pop-up untuk mencetak laporan PDF.'); return; }
  win.document.write(`<!doctype html><html lang="id"><meta charset="utf-8"><title>Laporan ${escapeHtml(SHOP.name)}</title><style>body{font:13px Arial,sans-serif;color:#3a1417;padding:28px}h1{margin:0 0 5px}p{color:#7b6264}section{display:flex;gap:25px;margin:25px 0}section div{padding:15px;background:#fdeeee;border-radius:8px;min-width:160px}b{display:block;margin-top:7px;font-size:18px}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:9px;border-bottom:1px solid #ddd;font-size:11px}th{background:#fbdcdc}</style><h1>Laporan Penjualan · ${escapeHtml(SHOP.name)}</h1><p>Dicetak ${new Date().toLocaleString('id-ID')} · Pendapatan dihitung dari pesanan berstatus lunas, termasuk ongkir.</p><section><div>Pendapatan hari ini<b>${formatPrice(incomeToday())}</b></div><div>Akumulasi bulan ini<b>${formatPrice(incomeMonth())}</b></div></section><table><thead><tr><th>Pesanan</th><th>Waktu lunas</th><th>Saluran</th><th>Pelanggan</th><th>Barang</th><th>Total</th></tr></thead><tbody>${body}</tbody></table><p>Pilih “Simpan sebagai PDF” pada dialog cetak.</p></html>`);
  win.document.close();
  setTimeout(() => { win.focus(); win.print(); }, 400); // dipanggil dari halaman ini (skrip inline diblokir CSP)
}

/* ---------- Panel admin ---------- */
function renderAdminAuth(message = '') {
  $('adminTabs').hidden = true;
  $('adminLogout').hidden = true;
  $('adminContent').innerHTML = `<section class="owner-auth-card"><div class="owner-lock">⌑</div><span class="eyebrow">AKSES PEMILIK</span><h2>Masuk ke panel admin</h2><p>Masukkan kata sandi owner untuk melanjutkan.</p><form id="ownerAuthForm"><label class="field">Kata sandi<input type="password" name="password" required minlength="8" maxlength="200" autocomplete="current-password" placeholder="Kata sandi owner"></label><div id="ownerAuthError" class="form-error" role="alert">${escapeHtml(message)}</div><button class="button button-dark" type="submit">Masuk<span>→</span></button></form><small class="owner-auth-note">Lupa kata sandi? Atur ulang lewat server dengan perintah <code>php artisan toko:password</code>.</small></section>`;
}

function statusBadge(o) {
  return o.status === 'paid' ? '<span class="status paid">Lunas</span>' : o.status === 'cancelled' ? '<span class="status cancelled">Batal</span>' : '<span class="status pending">Menunggu</span>';
}

function orderActions(o) {
  const id = escapeHtml(o.id);
  let html = '<div class="order-buttons">';
  if (o.status === 'pending') html += `<button data-order="paid" data-id="${id}">Tandai lunas</button><button class="cancel-order" data-order="cancelled" data-id="${id}">Batal</button>`;
  else if (isStoreSale(o) && o.status === 'paid') html += `<button class="cancel-order" data-order="cancelled" data-id="${id}">Batalkan</button>`;
  return `${html}<button data-receipt="${id}">Cetak resi</button></div>`;
}

function ordersTable(list) {
  if (!list.length) return '<div class="admin-empty">Belum ada pesanan. Pesanan online dan penjualan di toko akan muncul di sini.</div>';
  return `<div class="table-scroll"><table class="admin-table"><thead><tr><th>Pesanan</th><th>Pelanggan</th><th>Barang</th><th>Total</th><th>Status</th></tr></thead><tbody>${list.map(o => {
    const store = isStoreSale(o);
    const customer = `${escapeHtml(o.customer.name)}${o.customer.phone ? `<small>${escapeHtml(o.customer.phone)}</small>` : ''}${o.customer.address ? `<small>${escapeHtml(o.customer.address)}</small>` : ''}`;
    const cash = store && o.cashReceived != null ? `<small>Bayar ${formatPrice(o.cashReceived)} · kembali ${formatPrice(o.change || 0)}</small>` : '';
    return `<tr><td><span class="channel-badge${store ? ' store' : ''}">${channelLabel(o)}</span><b>${escapeHtml(o.id)}</b><small>${new Date(o.createdAt).toLocaleString('id-ID')}</small></td><td>${customer}</td><td>${o.items.map(i => `${escapeHtml(itemName(i))} × ${i.qty}`).join('<br>')}<small>${escapeHtml(o.delivery)} · ${escapeHtml(o.payment)}</small>${o.note ? `<small>Catatan: ${escapeHtml(o.note)}</small>` : ''}</td><td><b>${formatPrice(o.total)}</b>${store ? cash : `<small>Ongkir ${formatPrice(o.shipping)}</small>`}</td><td>${statusBadge(o)}${orderActions(o)}</td></tr>`;
  }).join('')}</tbody></table></div>`;
}

let adminQuery = '', adminSort = 'default', adminCat = 'Semua';
const ADMIN_SORTS = [['default', 'Urutan katalog'], ['name-asc', 'Nama A–Z'], ['name-desc', 'Nama Z–A'], ['price-asc', 'Harga termurah'], ['price-desc', 'Harga termahal'], ['stock-asc', 'Stok tersedikit'], ['stock-desc', 'Stok terbanyak'], ['sale', 'Diskon lebih dulu']];

function filteredAdminProducts() {
  const q = adminQuery.trim().toLocaleLowerCase('id');
  let list = PRODUCTS.filter(p => (adminCat === 'Semua' || p.category === adminCat) && (!q || p.name.toLocaleLowerCase('id').includes(q) || p.unit.toLocaleLowerCase('id').includes(q) || (p.barcode || '').toLocaleLowerCase('id').includes(q) || [...(p.variants || []), ...(p.packs || [])].some(v => v.label.toLocaleLowerCase('id').includes(q) || (v.barcode || '').toLocaleLowerCase('id').includes(q))));
  const cmp = {
    'name-asc': (a, b) => a.name.localeCompare(b.name, 'id'),
    'name-desc': (a, b) => b.name.localeCompare(a.name, 'id'),
    'price-asc': (a, b) => unitPrice(a) - unitPrice(b),
    'price-desc': (a, b) => unitPrice(b) - unitPrice(a),
    'stock-asc': (a, b) => a.stock - b.stock,
    'stock-desc': (a, b) => b.stock - a.stock,
    sale: (a, b) => Number(onSale(b)) - Number(onSale(a)),
  }[adminSort];
  if (cmp) list = [...list].sort(cmp);
  return list;
}

function barcodeNote(p) {
  const packs = (p.packs || []).filter(k => k.barcode);
  const codes = hasVariants(p) ? p.variants.filter(v => v.barcode).map(v => `${v.label}: ${v.barcode}`) : [...(p.barcode ? [packs.length ? `${p.unit}: ${p.barcode}` : p.barcode] : []), ...packs.map(k => `${k.label}: ${k.barcode}`)];
  return codes.length ? `<small class="barcode-note">▥ ${escapeHtml(codes.join(' · '))}</small>` : '';
}

function adminProductRow(p) {
  return `<tr><td><b>${p.image ? '▧ ' : `${escapeHtml(p.emoji || '')} `}${escapeHtml(p.name)}</b><small>${hasVariants(p) ? `${p.variants.length} varian: ${escapeHtml(p.variants.map(v => v.label).join(', '))}` : escapeHtml([p.unit, ...(p.packs || []).map(k => `${packText(k)}${k.price != null ? ` · ${formatPrice(k.price)}` : ''}`)].join(' · '))}${p.image ? ' · foto tersedia' : ''}</small>${barcodeNote(p)}</td><td>${escapeHtml(p.category)}</td><td>${hasVariants(p) && p.variants.length > 1 ? '<small class="price-from">mulai</small> ' : ''}${onSale(p) ? `<b class="admin-sale">${formatPrice(p.discountPrice)}</b> <span class="admin-sale-pill">−${discountPercent(p)}%</span><br><s class="price-old">${formatPrice(p.price)}</s>` : `<b>${formatPrice(p.price)}</b>`}</td><td><b>${p.stock}</b> ${isPreorder(p) ? '· pre-order' : '· tersedia'}${!hasVariants(p) && p.packs?.length ? `<small>≈ ${p.packs.map(k => `${Math.floor(Math.max(0, p.stock) / k.qty)} ${escapeHtml(k.label)}`).join(' · ')}</small>` : ''}</td><td><button class="small-action" data-edit-product="${escapeHtml(p.id)}">Ubah</button><button class="small-action danger" data-delete-product="${escapeHtml(p.id)}">Hapus</button></td></tr>`;
}

function updateAdminProductTable() {
  const body = $('adminProductBody');
  if (!body) return;
  const list = filteredAdminProducts();
  body.innerHTML = list.length ? list.map(adminProductRow).join('') : '<tr><td colspan="5" class="table-empty">Tidak ada barang yang cocok dengan pencarian.</td></tr>';
  $('adminResultCount').textContent = `${list.length} dari ${PRODUCTS.length} barang`;
}

function productAdminHtml() {
  if (adminCat !== 'Semua' && !CATEGORIES.includes(adminCat)) adminCat = 'Semua';
  return `<div class="admin-welcome"><div><span class="eyebrow">KATALOG</span><h2>Barang & kategori</h2><p>Perubahan langsung tampil bagi semua pembeli.</p></div><button class="admin-action primary" id="addProduct">＋ Tambah barang</button></div><div id="productFormSlot"></div><div class="admin-toolbar"><label class="admin-search"><span aria-hidden="true">⌕</span><input id="adminProductSearch" type="search" placeholder="Cari nama, satuan, atau barcode…" value="${escapeHtml(adminQuery)}" aria-label="Cari barang"></label><label class="admin-select"><span>Kategori</span><select id="adminProductCat" aria-label="Filter kategori"><option value="Semua">Semua kategori</option>${CATEGORIES.map(c => `<option value="${escapeHtml(c)}" ${adminCat === c ? 'selected' : ''}>${escapeHtml(c)}</option>`).join('')}</select></label><label class="admin-select"><span>Urutkan</span><select id="adminProductSort" aria-label="Urutkan barang">${ADMIN_SORTS.map(([v, l]) => `<option value="${v}" ${adminSort === v ? 'selected' : ''}>${l}</option>`).join('')}</select></label><span id="adminResultCount" class="admin-count"></span></div><div class="table-scroll"><table class="admin-table product-admin-table"><thead><tr><th>Barang</th><th>Kategori</th><th>Harga</th><th>Stok</th><th>Aksi</th></tr></thead><tbody id="adminProductBody"></tbody></table></div><section class="category-admin"><div class="admin-section-head"><div><h3>Kategori</h3><p>Tambah, ganti nama, atau hapus kategori kosong.</p></div><button class="admin-action" id="addCategory">＋ Kategori</button></div><div class="category-chips">${CATEGORIES.map(c => `<div class="category-chip"><span>${escapeHtml(c)}</span><button data-rename-category="${escapeHtml(c)}" title="Ubah nama">✎</button><button data-delete-category="${escapeHtml(c)}" title="Hapus">×</button></div>`).join('')}</div></section>`;
}

function settingsHtml() {
  const p = SHOP.profile || {};
  return `<div class="admin-welcome"><div><span class="eyebrow">TOKO</span><h2>Pengaturan & profil warung</h2><p>Atur identitas warung, kontak, dan profil toko yang tampil di website.</p></div></div><form id="settingsForm" class="admin-form settings-form"><h3>Identitas & kontak</h3><label>Nama warung<input name="shopName" required maxlength="60" value="${escapeHtml(SHOP.name)}"></label><label>Nomor WhatsApp warung<input name="whatsapp" inputmode="numeric" placeholder="62812xxxxxxxx" value="${escapeHtml(SHOP.whatsappNumber)}"><small>Gunakan kode negara 62, tanpa tanda + atau spasi.</small></label><h3>Profil toko</h3><label>Deskripsi singkat<textarea name="description" rows="3" maxlength="400" placeholder="Ceritakan sedikit tentang warungmu">${escapeHtml(p.description || '')}</textarea></label><label>Alamat toko<textarea name="address" rows="2" maxlength="250" placeholder="Nama jalan, RT/RW, kelurahan, patokan">${escapeHtml(p.address || '')}</textarea></label><label>Jam buka<input name="hours" maxlength="80" placeholder="Setiap hari · 05.00–21.00" value="${escapeHtml(p.hours || '')}"></label><label>Tautan Google Maps (opsional)<input name="mapsUrl" type="url" maxlength="500" placeholder="https://maps.app.goo.gl/..." value="${escapeHtml(p.mapsUrl || '')}"><small>Buka Google Maps, cari lokasi toko, tekan Bagikan lalu Salin tautan. Bila dikosongkan, tombol peta memakai alamat di atas.</small></label><div class="shipping-setting"><span class="service-icon orange">⌖</span><div><b>Ongkir promosi</b><small>Rp1.000 untuk seluruh area satu kecamatan</small></div><strong>${formatPrice(SHOP.shippingFee).replace(/Rp\s+/, 'Rp')}</strong></div><button class="button button-dark" type="submit">Simpan pengaturan <span>✓</span></button></form><section class="admin-form settings-form" id="profilePhotos"><h3>Foto toko</h3><p class="form-help">Tampilkan bagian depan toko agar pembeli mudah mengenali lokasinya. Maksimal 4 foto; foto pertama menjadi foto utama.</p><div id="profilePhotoGrid" class="profile-photo-grid"></div><label class="photo-add">＋ Tambah foto toko<input type="file" id="profilePhotoInput" accept="image/*"></label><div id="profilePhotoMsg" class="form-error" role="alert"></div></section><form id="changeOwnerPassword" class="admin-form settings-form password-change"><h3>Ubah kata sandi owner</h3><label>Kata sandi saat ini<input name="current" type="password" required autocomplete="current-password"></label><label>Kata sandi baru<input name="next" type="password" required minlength="8" maxlength="200" autocomplete="new-password"><small>Minimal 8 karakter.</small></label><button class="admin-action" type="submit">Perbarui kata sandi</button><div id="passwordChangeResult" class="form-error" role="alert"></div></form><div class="storage-note">Nomor WhatsApp dipakai pembeli untuk mengirim rincian pesanan. Semua data tersimpan di server dan sama di semua perangkat.</div>`;
}

function renderProfilePhotoGrid() {
  const grid = $('profilePhotoGrid');
  if (!grid) return;
  const photos = SHOP.profile?.photos || [];
  grid.innerHTML = photos.length
    ? photos.map((u, i) => `<figure class="profile-photo-item"><img src="${escapeHtml(u)}" alt="Foto toko ${i + 1}">${i === 0 ? '<span class="main-flag">Utama</span>' : ''}<button type="button" data-del-photo="${escapeHtml(u.split('/').pop())}" aria-label="Hapus foto">×</button></figure>`).join('')
    : '<div class="photo-empty">Belum ada foto toko.</div>';
  const input = $('profilePhotoInput');
  if (input) input.disabled = photos.length >= 4;
}

function renderAdmin() {
  stopCashierCamera();
  if (!adminUnlocked) { renderAdminAuth(); return; }
  $('adminTabs').hidden = false;
  $('adminLogout').hidden = false;
  const main = $('adminContent');
  const exportButtons = '<div class="report-actions"><button class="admin-action" data-export="csv">↓ Excel (.csv)</button><button class="admin-action primary" data-export="pdf">↓ PDF</button></div>';
  if (adminTab === 'overview') {
    const pending = ORDERS.filter(o => o.status === 'pending').length;
    main.innerHTML = `<div class="admin-welcome"><div><span class="eyebrow">DASHBOARD WARUNG</span><h2>Halo, ${escapeHtml(SHOP.name)} 👋</h2><p>Ringkasan penjualan dari pesanan yang sudah ditandai lunas.</p></div>${exportButtons}</div><div class="metric-grid"><article class="metric-card"><span>Pendapatan hari ini</span><b>${formatPrice(incomeToday())}</b><small>Pesanan lunas hari ini</small></article><article class="metric-card"><span>Akumulasi bulan ini</span><b>${formatPrice(incomeMonth())}</b><small>${new Date().toLocaleDateString('id-ID', { month: 'long', year: 'numeric' })}</small></article><article class="metric-card"><span>Menunggu konfirmasi</span><b>${pending}</b><small>Periksa dan perbarui status pesanan</small></article><article class="metric-card promo-metric"><span>Promo ongkir aktif</span><b>${formatPrice(SHOP.shippingFee).replace(/Rp\s+/, 'Rp')}</b><small>Seluruh area satu kecamatan</small></article></div><div class="admin-section"><div class="admin-section-head"><div><h3>Pesanan terbaru</h3><p>Tandai lunas setelah pembayaran diterima.</p></div><button class="text-button" data-goto="orders">Lihat semua →</button></div>${ordersTable(ORDERS.slice(0, 5))}</div><div class="storage-note">Data tersimpan di server. Pesanan dari semua perangkat muncul di sini; segarkan dengan membuka ulang panel.</div>`;
  } else if (adminTab === 'orders') {
    main.innerHTML = `<div class="admin-welcome"><div><span class="eyebrow">TRANSAKSI</span><h2>Pesanan & pendapatan</h2><p>Pendapatan dihitung dari pesanan bertanda “Lunas”, termasuk ongkir.</p></div>${exportButtons}</div><div class="metric-grid compact"><article class="metric-card"><span>Pendapatan hari ini</span><b>${formatPrice(incomeToday())}</b></article><article class="metric-card"><span>Akumulasi bulan ini</span><b>${formatPrice(incomeMonth())}</b></article></div><div class="admin-toolbar"><button class="admin-action" data-refresh-orders>↻ Segarkan pesanan</button><label class="admin-select"><span>Saluran</span><select id="orderChannel" aria-label="Filter saluran pesanan">${[['all', 'Semua'], ['online', 'Online'], ['store', 'Toko']].map(([v, l]) => `<option value="${v}" ${orderChannel === v ? 'selected' : ''}>${l}</option>`).join('')}</select></label>${receiptWidthSelect()}</div>${ordersTable(ORDERS.filter(o => orderChannel === 'all' || o.channel === orderChannel))}`;
  } else if (adminTab === 'cashier') {
    main.innerHTML = cashierHtml();
    updateCashier();
    setupCashierCamera();
    focusScan('cashierInput');
  } else if (adminTab === 'stockin') {
    main.innerHTML = stockInHtml();
    updateStockIn();
    setupCashierCamera();
    if (!stockRegister.code) focusScan('stockInput');
  } else if (adminTab === 'products') {
    main.innerHTML = productAdminHtml();
    updateAdminProductTable();
  } else {
    main.innerHTML = settingsHtml();
    renderProfilePhotoGrid();
  }
}

/* ---------- Kasir toko (penjualan offline) ---------- */
let orderChannel = 'all';
const sale = new Map(); // kunci keranjang -> jumlah
const saleForm = { payment: 'Tunai', cash: '', name: '', note: '' };
const STORE_PAYMENTS = ['Tunai', 'Transfer', 'QRIS'];
const saleTotal = () => [...sale.entries()].reduce((s, [key, n]) => { const l = lineOf(key); return s + (l ? unitPrice(l) * n : 0); }, 0);

// Semua baris yang bisa dijual: barang biasa, tiap varian, dan tiap kemasan yang punya harga
function saleCandidates() {
  return PRODUCTS.flatMap(p => (hasVariants(p) ? p.variants.map(v => lineOf(keyOf(p.id, v.id))) : [lineOf(p.id), ...sellPacks(p).map(k => lineOf(keyOf(p.id, null, k.id)))])).filter(Boolean);
}
// Semua baris untuk stok masuk: termasuk kemasan yang belum punya harga jual
function stockCandidates() {
  return PRODUCTS.flatMap(p => (hasVariants(p) ? p.variants.map(v => lineOf(keyOf(p.id, v.id))) : [lineOf(p.id), ...(p.packs || []).map(k => lineOf(keyOf(p.id, null, k.id)))])).filter(Boolean);
}
const lineBarcode = l => (l.v ? l.v.barcode : l.pack ? l.pack.barcode : l.p.barcode) || '';
const lineTitle = l => (l.v || l.pack ? `${l.name} (${l.unit})` : l.name);

function cashierHtml() {
  const today = wib().date;
  const todays = ORDERS.filter(o => isStoreSale(o) && wib(new Date(o.createdAt)).date === today);
  const todayTotal = todays.filter(isPaid).reduce((s, o) => s + o.total, 0);
  return `<div class="admin-welcome"><div><span class="eyebrow">KASIR TOKO</span><h2>Penjualan di toko</h2><p>Scan barcode atau ketik nama barang. Stok langsung berkurang saat penjualan disimpan.</p></div>${receiptWidthSelect()}</div>
<div class="cashier-grid"><section class="cashier-main"><form id="cashierScanForm" class="cashier-scan" autocomplete="off"><label class="admin-search"><span aria-hidden="true">▥</span><input id="cashierInput" placeholder="Scan barcode atau ketik nama barang…" aria-label="Scan barcode atau cari barang" enterkeyhint="done"></label><button type="button" class="admin-action" id="cashierCamera" hidden>Scan pakai kamera</button></form><div id="cashierMsg" class="cashier-msg" role="status" aria-live="polite"></div><div id="cashierResults" class="cashier-results"></div><div id="cashierCameraBox" class="cashier-camera" hidden><video id="cashierVideo" playsinline muted></video><button type="button" class="small-action" id="cashierCameraStop">Tutup kamera</button></div><div id="cashierLines" class="cashier-lines"></div></section>
<aside class="cashier-side admin-form"><div class="cashier-total"><span>Total belanja</span><b id="cashierTotal">${formatPrice(0)}</b></div><div class="cashier-pay" role="radiogroup" aria-label="Cara bayar">${STORE_PAYMENTS.map(m => `<label class="cashier-pay-option"><input type="radio" name="salePayment" value="${m}" ${saleForm.payment === m ? 'checked' : ''}><span>${m}</span></label>`).join('')}</div><label id="cashierCashField">Uang diterima<input id="cashierCash" type="number" min="0" step="500" inputmode="numeric" placeholder="Kosongkan bila uang pas" value="${escapeHtml(saleForm.cash)}"></label><div class="cashier-change" id="cashierChangeRow"><span>Kembalian</span><b id="cashierChange">${formatPrice(0)}</b></div><label>Nama pembeli (opsional)<input id="cashierName" maxlength="80" value="${escapeHtml(saleForm.name)}" placeholder="Pembeli di toko"></label><label>Catatan (opsional)<input id="cashierNote" maxlength="300" value="${escapeHtml(saleForm.note)}"></label><div id="cashierError" class="form-error" role="alert"></div><button type="button" class="button button-dark" id="cashierSave">Simpan & cetak resi <span>→</span></button><button type="button" class="text-button" id="cashierClear">Kosongkan keranjang kasir</button></aside></div>
<div class="admin-section cashier-today"><div class="admin-section-head"><div><h3>Penjualan toko hari ini</h3><p>${todays.length} transaksi · ${formatPrice(todayTotal)} lunas</p></div></div>${ordersTable(todays)}</div>`;
}

function cashierMessage(text, bad = false) {
  const box = $('cashierMsg');
  if (!box) return;
  box.textContent = text;
  box.classList.toggle('bad', bad);
}

function updateCashier() {
  const box = $('cashierLines');
  if (!box) return;
  for (const key of [...sale.keys()]) if (!lineOf(key)) sale.delete(key); // barang/varian sudah dihapus
  box.innerHTML = sale.size
    ? [...sale.entries()].map(([key, n]) => {
      const l = lineOf(key), k = escapeHtml(key);
      return `<div class="cashier-line"><div class="cashier-line-name"><b>${escapeHtml(lineTitle(l))}</b><small>${formatPrice(unitPrice(l))}${onSale(l) ? ` · diskon dari ${formatPrice(l.price)}` : ''}${l.pack ? ` · isi ${escapeHtml(countOf(l.per, l.p.unit))}` : ''} · stok ${l.stock}</small></div><div class="cashier-qty"><button type="button" data-sale-dec="${k}" aria-label="Kurangi">−</button><span>${n}</span><button type="button" data-sale-inc="${k}" aria-label="Tambah">+</button></div><b class="cashier-line-total">${formatPrice(unitPrice(l) * n)}</b><button type="button" class="small-action danger" data-sale-del="${k}" aria-label="Hapus baris">×</button></div>`;
    }).join('')
    : '<div class="admin-empty">Belum ada barang. Scan barcode atau cari nama barang untuk mulai.</div>';
  const total = saleTotal();
  $('cashierTotal').textContent = formatPrice(total);
  const cashMode = saleForm.payment === 'Tunai';
  $('cashierCashField').hidden = !cashMode;
  $('cashierChangeRow').hidden = !cashMode;
  if (cashMode) {
    const cash = saleForm.cash === '' ? total : Number(saleForm.cash);
    const change = cash - total;
    $('cashierChange').textContent = change < 0 ? `kurang ${formatPrice(-change)}` : formatPrice(change);
    $('cashierChangeRow').classList.toggle('bad', change < 0);
  }
  $('cashierSave').disabled = !sale.size;
}

function addSaleLine(key, qty = 1) {
  const l = lineOf(key);
  if (!l) return;
  const next = (sale.get(key) || 0) + qty;
  const room = lineRoom(l, sale, true);
  if (qty > 0 && next > room) {
    cashierMessage(l.units <= 0 ? `Stok ${lineTitle(l)} di sistem 0. Tambah stoknya lewat tab Stok masuk dulu.`
      : room < l.stock ? `Stok ${lineTitle(l)} tinggal ${room}${l.pack ? ` ${l.unit}` : ''}, sisanya sudah ada di keranjang kasir.`
      : `Stok ${lineTitle(l)} di sistem tinggal ${l.stock}${l.pack ? ` ${l.unit} (${countOf(l.units, l.p.unit)})` : ''}.`, true);
    return;
  }
  if (next < 1) sale.delete(key); else sale.set(key, next);
  if (qty > 0) cashierMessage(`✓ ${lineTitle(l)} ditambahkan (${next}).`);
  updateCashier();
}

function showCashierResults(text) {
  const out = $('cashierResults');
  if (!out) return [];
  const q = text.trim().toLocaleLowerCase('id');
  if (q.length < 2) { out.innerHTML = ''; return []; }
  const found = saleCandidates().filter(l => lineTitle(l).toLocaleLowerCase('id').includes(q) || lineBarcode(l).toLocaleLowerCase('id').startsWith(q)).slice(0, 8);
  out.innerHTML = found.map(l => `<button type="button" class="cashier-result" data-sale-add="${escapeHtml(l.key)}"><span>${escapeHtml(lineTitle(l))}<small>${lineBarcode(l) ? `▥ ${escapeHtml(lineBarcode(l))} · ` : ''}stok ${l.stock}</small></span><b>${formatPrice(unitPrice(l))}</b></button>`).join('');
  return found;
}

// Enter dari scanner atau keyboard: cocokkan barcode dulu, lalu nama barang
function cashierLookup(raw) {
  const text = String(raw || '').trim();
  if (!text) return;
  const code = text.toUpperCase();
  const match = saleCandidates().find(l => lineBarcode(l) === code);
  const input = $('cashierInput');
  if (match) {
    addSaleLine(match.key);
    if (input) input.value = '';
    showCashierResults('');
    return;
  }
  const unpriced = stockCandidates().find(l => l.pack && !l.priced && lineBarcode(l) === code);
  if (unpriced) {
    cashierMessage(`${lineTitle(unpriced)} belum punya harga jual. Isi harganya di tab Barang & kategori, atau scan barcode satuannya.`, true);
    if (input) input.select();
    return;
  }
  const found = showCashierResults(text);
  if (found.length === 1) {
    addSaleLine(found[0].key);
    if (input) input.value = '';
    showCashierResults('');
  } else if (!found.length) {
    cashierMessage(`Barang dengan kode atau nama “${text}” tidak ditemukan. Daftarkan barcode-nya di tab Stok masuk atau Barang & kategori.`, true);
    if (input) input.select();
  } else {
    cashierMessage('Ada beberapa barang yang cocok. Pilih salah satu di bawah.');
  }
}

async function saveSale() {
  const err = $('cashierError'), button = $('cashierSave');
  err.textContent = '';
  if (!sale.size) { err.textContent = 'Belum ada barang di kasir.'; return; }
  const body = {
    items: [...sale.entries()].map(([key, qty]) => { const { id, variantId, packId } = splitKey(key); return { id, qty, ...(variantId ? { variantId } : {}), ...(packId ? { packId } : {}) }; }),
    payment: saleForm.payment,
    cashReceived: saleForm.payment === 'Tunai' && saleForm.cash !== '' ? Number(saleForm.cash) : null,
    customerName: saleForm.name.trim(),
    note: saleForm.note.trim(),
  };
  button.disabled = true;
  try {
    const { order } = await adminCall('/sales', { method: 'POST', body });
    ORDERS = [order, ...ORDERS.filter(o => o.id !== order.id)];
    sale.clear();
    Object.assign(saleForm, { cash: '', name: '', note: '' });
    await refreshShop().catch(() => {}); // stok berkurang di server
    renderAdmin();
    cashierMessage(`✓ Penjualan ${order.id} tersimpan.`);
    printReceipt(order);
  } catch (error) {
    if (error.status !== 401) { err.textContent = error.message; button.disabled = false; }
  }
}

/* Kotak scan & scanner barcode.
   Scanner (USB, dongle, atau Bluetooth) bekerja seperti keyboard: mengetik angka barcode lalu Enter.
   - Di HP/tablet (layar sentuh) kotak scan tidak dipilih otomatis, supaya keyboard layar tidak muncul menutupi daftar.
   - Ketikan scanner tetap masuk ke kotak scan walau kotaknya tidak sedang dipilih (mis. sesudah menekan tombol +),
     dan Enter dari scanner tidak ikut "menekan" tombol yang terakhir disentuh. */
const TOUCH_SCREEN = !!window.matchMedia?.('(pointer: coarse)')?.matches;
function focusScan(id) { if (!TOUCH_SCREEN) $(id)?.focus(); }
document.addEventListener('keydown', e => {
  if (adminTab !== 'cashier' && adminTab !== 'stockin') return;
  if (!$('adminDialog').open || e.ctrlKey || e.metaKey || e.altKey || e.isComposing) return;
  const t = e.target;
  if (t !== document.body && !t.closest?.('#adminDialog')) return;
  if (t.closest?.('input, textarea, select, [contenteditable="true"]')) return;
  const input = $(adminTab === 'cashier' ? 'cashierInput' : 'stockInput');
  if (!input) return;
  if (e.key.length === 1 && (e.key !== ' ' || input.value)) {
    e.preventDefault();
    input.value += e.key;
    input.dispatchEvent(new Event('input', { bubbles: true }));
  } else if (e.key === 'Enter' && input.value.trim()) {
    e.preventDefault();
    input.form.requestSubmit();
  }
});

/* Scan pakai kamera: hanya muncul bila browser mendukung BarcodeDetector (Chrome Android, dll.) dan situs memakai HTTPS */
let cameraStream = null, cameraTimer = null, lastCameraCode = '', lastCameraAt = 0;
function setupCashierCamera() {
  const btn = $('cashierCamera');
  if (btn) btn.hidden = !('BarcodeDetector' in window && window.isSecureContext && navigator.mediaDevices?.getUserMedia);
}
async function startCashierCamera() {
  const box = $('cashierCameraBox'), video = $('cashierVideo');
  try {
    const wanted = ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39', 'code_93', 'itf', 'codabar', 'qr_code'];
    const supported = await window.BarcodeDetector.getSupportedFormats();
    const formats = wanted.filter(f => supported.includes(f));
    if (!formats.length) throw new Error('Kamera perangkat ini belum bisa membaca barcode. Pakai scanner USB atau ketik kodenya.');
    const detector = new window.BarcodeDetector({ formats });
    cameraStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
    video.srcObject = cameraStream;
    await video.play();
    box.hidden = false;
    const tick = async () => {
      if (!cameraStream) return;
      try {
        const [hit] = await detector.detect(video);
        const now = Date.now();
        if (hit?.rawValue && (hit.rawValue !== lastCameraCode || now - lastCameraAt > 1500)) {
          lastCameraCode = hit.rawValue; lastCameraAt = now;
          (adminTab === 'stockin' ? stockInLookup : cashierLookup)(hit.rawValue);
        }
      } catch { /* bingkai belum siap */ }
      cameraTimer = setTimeout(tick, 250);
    };
    tick();
  } catch (error) {
    stopCashierCamera();
    (adminTab === 'stockin' ? stockMessage : cashierMessage)(error.name === 'NotAllowedError' ? 'Izin kamera ditolak. Izinkan kamera di pengaturan browser, atau pakai scanner USB.' : (error.message || 'Kamera tidak dapat dibuka.'), true);
  }
}
function stopCashierCamera() {
  clearTimeout(cameraTimer); cameraTimer = null;
  if (cameraStream) cameraStream.getTracks().forEach(t => t.stop());
  cameraStream = null;
  const box = $('cashierCameraBox');
  if (box) box.hidden = true;
}

/* ---------- Stok masuk: scan barcode dus/renceng/satuan, stok bertambah sesuai isinya ---------- */
const stockIn = new Map(); // kunci baris -> jumlah kemasan/satuan yang datang
const stockInForm = { note: '' };
let stockHistory = null; // null = belum dimuat
const stockRegister = { code: '', productId: '', as: 'pack', variantId: '', label: 'Dus', qty: '', price: '' };

function stockMessage(text, bad = false) {
  const box = $('stockMsg');
  if (!box) return;
  box.textContent = text;
  box.classList.toggle('bad', bad);
}

const stockUnits = (l, n) => `+${countOf(n * l.per, l.v ? l.v.label : l.p.unit)}`;

function stockInHtml() {
  return `<div class="admin-welcome"><div><span class="eyebrow">STOK MASUK</span><h2>Tambah stok dari barang datang</h2><p>Scan barcode dus, renceng, atau satuan. Stok bertambah sesuai isi kemasannya setelah kamu tekan Simpan.</p></div></div>
<div class="cashier-grid"><section class="cashier-main"><form id="stockScanForm" class="cashier-scan" autocomplete="off"><label class="admin-search"><span aria-hidden="true">▥</span><input id="stockInput" placeholder="Scan barcode atau ketik nama barang…" aria-label="Scan barcode atau cari barang" enterkeyhint="done"></label><button type="button" class="admin-action" id="cashierCamera" hidden>Scan pakai kamera</button></form><div id="stockMsg" class="cashier-msg" role="status" aria-live="polite"></div><div id="stockResults" class="cashier-results"></div><div id="cashierCameraBox" class="cashier-camera" hidden><video id="cashierVideo" playsinline muted></video><button type="button" class="small-action" id="cashierCameraStop">Tutup kamera</button></div><div id="stockRegisterSlot"></div><div id="stockLines" class="cashier-lines"></div></section>
<aside class="cashier-side admin-form"><div class="cashier-total"><span>Barang masuk</span><b id="stockCount">0 baris</b></div><label>Catatan (opsional)<input id="stockNote" maxlength="200" value="${escapeHtml(stockInForm.note)}" placeholder="Mis. dari agen, nota no. 12"></label><div id="stockError" class="form-error" role="alert"></div><button type="button" class="button button-dark" id="stockSave">Simpan stok masuk <span>→</span></button><button type="button" class="text-button" id="stockClear">Kosongkan daftar</button></aside></div>
<div class="admin-section"><div class="admin-section-head"><div><h3>Riwayat stok masuk</h3><p>50 catatan terakhir.</p></div></div><div id="stockHistory">${stockHistoryHtml()}</div></div>`;
}

function stockHistoryHtml() {
  if (stockHistory === null) return '<div class="admin-empty">Memuat riwayat…</div>';
  if (!stockHistory.length) return '<div class="admin-empty">Belum ada stok masuk yang dicatat.</div>';
  return `<div class="table-scroll"><table class="admin-table"><thead><tr><th>Waktu</th><th>Barang</th><th>Masuk</th><th>Stok jadi</th></tr></thead><tbody>${stockHistory.map(e => `<tr><td>${escapeHtml(new Date(e.createdAt).toLocaleString('id-ID'))}</td><td><b>${escapeHtml(e.name)}</b>${e.note ? `<small>${escapeHtml(e.note)}</small>` : ''}</td><td>${e.packQty > 1 ? `${e.qty} ${escapeHtml(e.unit)} (isi ${e.packQty})<small>= +${escapeHtml(countOf(e.units, e.baseUnit))}</small>` : `+${escapeHtml(countOf(e.units, e.baseUnit))}`}</td><td>${escapeHtml(countOf(e.stockAfter, e.baseUnit))}</td></tr>`).join('')}</tbody></table></div>`;
}

async function loadStockHistory() {
  try { stockHistory = (await adminCall('/stock-in')).entries; }
  catch (error) { if (error.status === 401) return; stockHistory = []; }
  const box = $('stockHistory');
  if (box) box.innerHTML = stockHistoryHtml();
}

function updateStockIn() {
  const box = $('stockLines');
  if (!box) return;
  for (const key of [...stockIn.keys()]) if (!lineOf(key)) stockIn.delete(key);
  box.innerHTML = stockIn.size
    ? [...stockIn.entries()].map(([key, n]) => {
      const l = lineOf(key), k = escapeHtml(key);
      return `<div class="cashier-line"><div class="cashier-line-name"><b>${escapeHtml(lineTitle(l))}</b><small>${l.pack ? `isi ${escapeHtml(countOf(l.per, l.p.unit))} · ` : ''}stok sekarang ${escapeHtml(countOf(l.units, l.v ? l.v.label : l.p.unit))}</small></div><div class="cashier-qty"><button type="button" data-stock-dec="${k}" aria-label="Kurangi">−</button><span>${n}</span><button type="button" data-stock-inc="${k}" aria-label="Tambah">+</button></div><b class="cashier-line-total">${escapeHtml(stockUnits(l, n))}</b><button type="button" class="small-action danger" data-stock-del="${k}" aria-label="Hapus baris">×</button></div>`;
    }).join('')
    : '<div class="admin-empty">Belum ada barang. Scan barcode dus atau cari nama barang untuk mulai.</div>';
  $('stockCount').textContent = `${stockIn.size} baris`;
  $('stockSave').disabled = !stockIn.size;
  renderStockRegister();
}

function addStockLine(key, qty = 1) {
  const l = lineOf(key);
  if (!l) return;
  const next = (stockIn.get(key) || 0) + qty;
  if (next > 999) { stockMessage('Maksimal 999 per baris.', true); return; }
  if (!stockIn.has(key) && stockIn.size >= 40) { stockMessage('Maksimal 40 baris sekali simpan. Simpan dulu daftar ini.', true); return; }
  if (next < 1) stockIn.delete(key); else stockIn.set(key, next);
  if (qty > 0) stockMessage(`✓ ${lineTitle(l)} ${next}× (${stockUnits(l, next)})`);
  updateStockIn();
}

function showStockResults(text) {
  const out = $('stockResults');
  if (!out) return [];
  const q = text.trim().toLocaleLowerCase('id');
  if (q.length < 2) { out.innerHTML = ''; return []; }
  const found = stockCandidates().filter(l => lineTitle(l).toLocaleLowerCase('id').includes(q) || lineBarcode(l).toLocaleLowerCase('id').startsWith(q)).slice(0, 8);
  out.innerHTML = found.map(l => `<button type="button" class="cashier-result" data-stock-add="${escapeHtml(l.key)}"><span>${escapeHtml(lineTitle(l))}<small>${lineBarcode(l) ? `▥ ${escapeHtml(lineBarcode(l))} · ` : ''}${l.pack ? `isi ${l.per} · ` : ''}stok ${l.units}</small></span><b>${escapeHtml(stockUnits(l, 1))}</b></button>`).join('');
  return found;
}

// Kode barcode: huruf besar, 3–32 karakter tanpa spasi (sama dengan aturan server)
const looksLikeBarcode = text => /^[A-Za-z0-9._\-]{3,32}$/.test(text) && /\d/.test(text);

function stockInLookup(raw) {
  const text = String(raw || '').trim();
  if (!text) return;
  const code = text.toUpperCase();
  const input = $('stockInput');
  const match = stockCandidates().find(l => lineBarcode(l) === code);
  if (match) {
    addStockLine(match.key);
    if (input) input.value = '';
    showStockResults('');
    return;
  }
  const found = showStockResults(text);
  if (found.length === 1 && !looksLikeBarcode(text)) {
    addStockLine(found[0].key);
    if (input) input.value = '';
    showStockResults('');
  } else if (!found.length && looksLikeBarcode(text)) {
    // Barcode belum dikenal: tawarkan untuk menghubungkannya ke barang
    Object.assign(stockRegister, { code, productId: '', as: 'pack', variantId: '', label: 'Dus', qty: '', price: '' });
    stockMessage(`Barcode ${code} belum terdaftar. Hubungkan ke barang di bawah ini.`, true);
    if (input) input.value = '';
    showStockResults('');
    renderStockRegister();
  } else if (!found.length) {
    stockMessage(`Barang “${text}” tidak ditemukan. Tambahkan barangnya dulu di tab Barang & kategori.`, true);
    if (input) input.select();
  } else {
    stockMessage(found.length === 1 ? 'Ketuk barangnya di bawah untuk menambahkan.' : 'Ada beberapa yang cocok. Pilih salah satu di bawah.');
  }
}

function renderStockRegister() {
  const slot = $('stockRegisterSlot');
  if (!slot) return;
  const r = stockRegister;
  if (!r.code) { slot.innerHTML = ''; return; }
  const p = findProduct(r.productId);
  const multi = hasVariants(p);
  if (multi && r.as === 'pack') r.as = 'base';
  const options = [...PRODUCTS].sort((a, b) => a.name.localeCompare(b.name, 'id')).map(x => `<option value="${escapeHtml(x.id)}" ${x.id === r.productId ? 'selected' : ''}>${escapeHtml(x.name)}${hasVariants(x) ? '' : ` · ${escapeHtml(x.unit)}`}</option>`).join('');
  const baseTaken = p && !multi && p.barcode;
  slot.innerHTML = `<form id="barcodeRegisterForm" class="admin-form register-form"><div class="admin-form-title"><b>Barcode baru: ${escapeHtml(r.code)}</b><button type="button" class="text-button" id="registerCancel">Tutup ×</button></div>
<label>Barang<select name="productId" required><option value="">Pilih barang…</option>${options}</select><small>Barangnya belum ada? Tambahkan dulu di tab Barang & kategori.</small></label>
${p ? `<div class="register-as" role="radiogroup" aria-label="Barcode ini untuk"><label class="cashier-pay-option"><input type="radio" name="as" value="pack" ${r.as === 'pack' ? 'checked' : ''} ${multi ? 'disabled' : ''}><span>Kemasan (dus, renceng)</span></label><label class="cashier-pay-option"><input type="radio" name="as" value="base" ${r.as === 'base' ? 'checked' : ''}><span>${multi ? 'Varian' : `Per ${escapeHtml(p.unit)}`}</span></label></div>
${multi ? '<small class="form-help">Barang bervarian tidak bisa punya kemasan; barcode ini dipakai untuk salah satu varian.</small>' : ''}
${r.as === 'pack' ? `<div class="register-fields"><label>Nama kemasan<input name="label" maxlength="40" required value="${escapeHtml(r.label)}" placeholder="Dus, Renceng"></label><label>Isi (jumlah ${escapeHtml(String(p.unit).replace(/^per\s+/i, ''))})<input name="qty" type="number" min="2" max="10000" step="1" required value="${escapeHtml(r.qty)}" placeholder="40"></label><label>Harga jual (opsional)<input name="price" type="number" min="0" step="100" value="${escapeHtml(r.price)}" placeholder="Kosongkan bila tidak dijual utuh"></label></div>`
    : multi ? `<label>Varian<select name="variantId" required><option value="">Pilih varian…</option>${p.variants.map(v => `<option value="${v.id}" ${String(v.id) === String(r.variantId) ? 'selected' : ''} ${v.barcode ? 'disabled' : ''}>${escapeHtml(v.label)}${v.barcode ? ` (sudah ada ${escapeHtml(v.barcode)})` : ''}</option>`).join('')}</select></label>`
    : baseTaken ? `<small class="form-help bad">${escapeHtml(p.name)} sudah punya barcode ${escapeHtml(p.barcode)}. Pilih “Kemasan”, atau ganti barcode-nya di tab Barang & kategori.</small>` : ''}` : ''}
<div id="registerError" class="form-error" role="alert"></div><div class="form-actions"><button type="submit" class="admin-action primary" ${!p || (r.as === 'base' && baseTaken) ? 'disabled' : ''}>Simpan barcode & tambahkan</button></div></form>`;
}

async function saveBarcodeRegister() {
  const r = stockRegister, err = $('registerError');
  const body = { barcode: r.code, productId: r.productId, as: r.as };
  if (r.as === 'pack') {
    const qty = Number(r.qty);
    if (!r.label.trim() || !Number.isInteger(qty) || qty < 2) { err.textContent = 'Isi nama kemasan dan isinya (minimal 2).'; return; }
    body.pack = { label: r.label.trim(), qty, price: r.price === '' ? null : Number(r.price) };
  } else if (hasVariants(findProduct(r.productId))) {
    if (!r.variantId) { err.textContent = 'Pilih varian untuk barcode ini.'; return; }
    body.variantId = Number(r.variantId);
  }
  err.textContent = '';
  try {
    const { product } = await adminCall('/barcodes', { method: 'POST', body });
    PRODUCTS = PRODUCTS.map(x => (x.id === product.id ? product : x));
    const code = r.code;
    Object.assign(stockRegister, { code: '' });
    const l = stockCandidates().find(x => lineBarcode(x) === code);
    if (l) addStockLine(l.key); else updateStockIn();
    renderProducts();
    focusScan('stockInput');
  } catch (error) { if (error.status !== 401) err.textContent = error.message; }
}

async function saveStockIn() {
  const err = $('stockError'), button = $('stockSave');
  err.textContent = '';
  if (!stockIn.size) { err.textContent = 'Daftar barang masuk masih kosong.'; return; }
  const body = {
    items: [...stockIn.entries()].map(([key, qty]) => { const { id, variantId, packId } = splitKey(key); return { id, qty, ...(variantId ? { variantId } : {}), ...(packId ? { packId } : {}) }; }),
    note: stockInForm.note.trim(),
  };
  button.disabled = true;
  try {
    const res = await adminCall('/stock-in', { method: 'POST', body });
    stockHistory = res.entries;
    stockIn.clear();
    stockInForm.note = '';
    await refreshShop().catch(() => {});
    renderAdmin();
    stockMessage(`✓ Stok ${res.saved} barang sudah ditambahkan.`);
  } catch (error) {
    if (error.status !== 401) { err.textContent = error.message; button.disabled = false; }
  }
}

/* ---------- Cetak resi (printer thermal 58/80 mm atau printer biasa) ---------- */
const RECEIPT_KEY = 'toko-receipt-width'; // hanya pilihan ukuran kertas di perangkat ini
const receiptWidth = () => { try { return localStorage.getItem(RECEIPT_KEY) === '80' ? '80' : '58'; } catch { return '58'; } };
function receiptWidthSelect() {
  const w = receiptWidth();
  return `<label class="admin-select"><span>Kertas resi</span><select id="receiptWidth" aria-label="Ukuran kertas resi"><option value="58" ${w === '58' ? 'selected' : ''}>58 mm</option><option value="80" ${w === '80' ? 'selected' : ''}>80 mm</option></select></label>`;
}
const receiptDate = iso => `${new Intl.DateTimeFormat('id-ID', { timeZone: 'Asia/Jakarta', day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(new Date(iso))} WIB`;

function receiptHtml(o) {
  const store = isStoreSale(o), p = SHOP.profile || {};
  const row = (label, value, cls = '') => `<div class="r-row ${cls}"><span>${label}</span><span>${value}</span></div>`;
  const status = { paid: 'LUNAS', pending: 'BELUM DIBAYAR', cancelled: 'DIBATALKAN' }[o.status] || o.status;
  const items = o.items.map(i => `<div class="r-item"><div>${escapeHtml(i.name)}${i.unit ? ` (${escapeHtml(i.unit)})` : ''}</div>${row(`${i.qty} × ${formatPrice(i.price)}`, formatPrice(i.price * i.qty))}${i.listPrice > i.price ? `<div class="r-note">Hemat ${formatPrice((i.listPrice - i.price) * i.qty)}</div>` : ''}</div>`).join('');
  const customer = store
    ? (o.customer.name && o.customer.name !== 'Pembeli di toko' ? row('Pembeli', escapeHtml(o.customer.name)) : '')
    : `${row('Penerima', escapeHtml(o.customer.name))}${row('No. HP', escapeHtml(o.customer.phone))}<div class="r-address">${escapeHtml(o.customer.address)}</div>${row('Antar', escapeHtml(o.delivery))}`;
  const cash = store && o.cashReceived != null ? `${row('Bayar', formatPrice(o.cashReceived))}${row('Kembali', formatPrice(o.change || 0))}` : '';
  return `<div class="receipt w${receiptWidth()}"><div class="r-head"><b>${escapeHtml(SHOP.name)}</b>${p.address ? `<div>${escapeHtml(p.address)}</div>` : ''}${SHOP.whatsappNumber ? `<div>WA ${escapeHtml(prettyPhone(SHOP.whatsappNumber))}</div>` : ''}</div><hr>${row('No.', escapeHtml(o.id))}${row('Tanggal', receiptDate(o.createdAt))}${row('Jenis', store ? 'Beli di toko' : 'Pesanan online')}${customer}<hr>${items}<hr>${store ? '' : `${row('Subtotal', formatPrice(o.subtotal))}${row('Ongkir', formatPrice(o.shipping))}`}${row('TOTAL', formatPrice(o.total), 'r-total')}${row('Pembayaran', escapeHtml(o.payment))}${cash}${row('Status', status)}${o.note ? `<div class="r-note">Catatan: ${escapeHtml(o.note)}</div>` : ''}<hr><div class="r-foot">Terima kasih sudah berbelanja!<br>Simpan resi ini sebagai bukti.</div></div>`;
}

function printReceipt(order) {
  if (!order) return;
  const area = $('receiptPrint');
  area.innerHTML = receiptHtml(order);
  // Ukuran halaman cetak mengikuti lebar kertas yang dipilih
  let pageStyle = $('receiptPageStyle');
  if (!pageStyle) { pageStyle = document.createElement('style'); pageStyle.id = 'receiptPageStyle'; document.head.append(pageStyle); }
  pageStyle.textContent = `@media print{@page{size:${receiptWidth()}mm auto;margin:0}}`;
  document.body.classList.add('printing-receipt');
  const done = () => { document.body.classList.remove('printing-receipt'); area.innerHTML = ''; pageStyle.textContent = ''; window.removeEventListener('afterprint', done); };
  window.addEventListener('afterprint', done);
  setTimeout(() => window.print(), 50);
}

async function openAdmin() {
  if (!$('adminDialog').open) $('adminDialog').showModal();
  $('adminContent').innerHTML = '<div class="admin-empty">Memuat…</div>';
  try {
    const me = await api('/admin/me');
    adminUnlocked = me.authenticated;
    if (adminUnlocked) ORDERS = (await adminCall('/orders')).orders;
  } catch (error) {
    adminUnlocked = false;
    renderAdminAuth(error.message);
    return;
  }
  renderAdmin();
}

function compressProductPhoto(file, maxSide = 900, quality = 0.78) {
  return new Promise((resolve, reject) => {
    if (file.size > 8 * 1024 * 1024) { reject(new Error('Ukuran foto maksimal 8 MB.')); return; }
    const reader = new FileReader();
    reader.onerror = () => reject(new Error('Foto tidak dapat dibaca.'));
    reader.onload = () => {
      const image = new Image();
      image.onerror = () => reject(new Error('Format foto tidak didukung.'));
      image.onload = () => {
        const scale = Math.min(1, maxSide / Math.max(image.width, image.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(image.width * scale));
        canvas.height = Math.max(1, Math.round(image.height * scale));
        canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
        resolve(canvas.toDataURL('image/jpeg', quality));
      };
      image.src = reader.result;
    };
    reader.readAsDataURL(file);
  });
}

function showProductForm(product = null) {
  const photo = { value: product?.image || '', changed: false };
  const slot = $('productFormSlot');
  const emojiOptions = [['', 'Tanpa emoji'], ['🛍️', 'Belanja'], ['🌾', 'Beras'], ['🥚', 'Telur'], ['🥬', 'Sayur'], ['🥕', 'Wortel'], ['🍅', 'Tomat'], ['🥛', 'Susu'], ['🍜', 'Mi'], ['💧', 'Minuman'], ['🍪', 'Snack'], ['🥐', 'Roti']];
  if (product?.emoji && !emojiOptions.some(x => x[0] === product.emoji)) emojiOptions.unshift([product.emoji, 'Emoji saat ini']);
  slot.innerHTML = `<form class="admin-form product-form" id="productForm"><div class="admin-form-title"><b>${product ? 'Ubah barang' : 'Tambah barang baru'}</b><button type="button" class="text-button" id="cancelProduct">Tutup ×</button></div><div class="product-fields"><label>Nama barang<input name="name" required maxlength="80" value="${escapeHtml(product?.name || '')}" placeholder="Contoh: Telur ayam"></label><label>Harga (rupiah)<input name="price" type="number" min="0" step="100" required value="${product?.price ?? ''}" placeholder="0"></label><label class="discount-field">Harga diskon (opsional)<input name="discountPrice" type="number" min="0" step="100" value="${product?.discountPrice ?? ''}" placeholder="Kosongkan bila tidak diskon"><small id="discountHint">Harus lebih rendah dari harga normal. Barang diskon tampil merah dan disorot.</small></label><label>Satuan<input name="unit" required maxlength="40" value="${escapeHtml(product?.unit || '')}" placeholder="per bungkus, 1 kg"></label><label>Kategori<select name="category" required>${CATEGORIES.map(c => `<option ${product?.category === c ? 'selected' : ''} value="${escapeHtml(c)}">${escapeHtml(c)}</option>`).join('')}</select></label><label>Stok tersedia<input name="stock" type="number" min="0" step="1" required value="${product?.stock ?? 0}"><small>Isi 0 untuk stok kosong. Sayur stok 0 menjadi pre-order untuk besok.</small></label><label>Barcode (opsional)<input name="barcode" maxlength="32" autocomplete="off" value="${escapeHtml(product?.barcode || '')}" placeholder="Scan atau ketik kode"><small>Klik kolom ini lalu scan barangnya dengan scanner.</small></label><label>Emoji (opsional)<select name="emoji">${emojiOptions.map(([v, label]) => `<option value="${escapeHtml(v)}" ${product?.emoji === v ? 'selected' : ''}>${escapeHtml(v || '○')} ${label}</option>`).join('')}</select></label><label>Foto barang (opsional)<input id="productPhotoInput" type="file" accept="image/*"><small>Foto diperkecil otomatis; maksimal 8 MB.</small></label><div class="photo-editor"><img id="productPhotoPreview" src="${escapeHtml(photo.value)}" alt="Pratinjau foto" ${photo.value ? '' : 'hidden'}><span id="photoEmpty" ${photo.value ? 'hidden' : ''}>Belum ada foto</span><button type="button" class="small-action danger" id="removeProductPhoto" ${photo.value ? '' : 'hidden'}>Hapus foto</button></div><label>Label kecil (opsional)<input name="tag" maxlength="30" value="${escapeHtml(product?.tag || '')}" placeholder="Promo, Segar"></label><label class="full-field">Deskripsi barang (opsional)<textarea name="description" rows="2" maxlength="400" placeholder="Contoh: Minyak goreng sawit, kemasan pouch. Tampil di halaman detail.">${escapeHtml(product?.description || '')}</textarea></label><div class="variant-editor full-field" id="variantEditor"><div class="variant-editor-head"><div><b>Varian barang (opsional)</b><small>Contoh: 1 liter dan ½ liter dengan harga dan stok masing-masing. Bila ada varian, harga, satuan, dan stok di atas dihitung otomatis dari varian.</small></div><button type="button" class="small-action" id="addVariant">+ Tambah varian</button></div><div class="variant-rows" id="variantRows"></div></div><div class="variant-editor pack-editor full-field" id="packEditor"><div class="variant-editor-head"><div><b>Satuan kemasan (opsional)</b><small>Contoh: Renceng isi 10, Dus isi 40. Stok tetap dihitung dalam satuan di atas, jadi 1 dus yang di-scan di tab Stok masuk menambah stok sebanyak isinya. Isi harga bila kemasan juga dijual utuh di kasir dan toko online; kosongkan bila hanya untuk stok masuk.</small></div><button type="button" class="small-action" id="addPack">+ Tambah kemasan</button></div><div class="variant-rows pack-rows" id="packRows"></div></div><small class="pack-off-note full-field" id="packOffNote" hidden>Satuan kemasan (renceng, dus) hanya bisa untuk barang tanpa varian.</small></div><div id="productFormError" class="form-error" role="alert"></div><div class="form-actions"><button type="submit" class="admin-action primary">Simpan barang</button><button type="button" class="admin-action" id="cancelProduct2">Batal</button></div></form>`;
  const fileInput = $('productPhotoInput'), preview = $('productPhotoPreview'), empty = $('photoEmpty'), remove = $('removeProductPhoto');
  fileInput.addEventListener('change', async () => {
    if (!fileInput.files?.[0]) return;
    try {
      photo.value = await compressProductPhoto(fileInput.files[0]); photo.changed = true;
      preview.src = photo.value; preview.hidden = false; empty.hidden = true; remove.hidden = false;
    } catch (error) { alert(error.message); fileInput.value = ''; }
  });
  remove.addEventListener('click', () => {
    photo.value = ''; photo.changed = true;
    preview.removeAttribute('src'); preview.hidden = true; empty.hidden = false; remove.hidden = true; fileInput.value = '';
  });
  const priceInput = slot.querySelector('input[name=price]'), discountInput = slot.querySelector('input[name=discountPrice]'), hint = $('discountHint');
  const defaultHint = hint.textContent;
  const updateDiscountHint = () => {
    const price = Number(priceInput.value), d = discountInput.value === '' ? null : Number(discountInput.value);
    if (d === null) { hint.textContent = defaultHint; hint.classList.remove('bad', 'good'); return; }
    if (!Number.isFinite(d) || d < 0 || d >= price) { hint.textContent = 'Harga diskon harus lebih rendah dari harga normal.'; hint.classList.add('bad'); hint.classList.remove('good'); return; }
    hint.textContent = `Pembeli hemat ${formatPrice(price - d)} (${Math.max(1, Math.round((1 - d / price) * 100))}%).`;
    hint.classList.add('good'); hint.classList.remove('bad');
  };
  priceInput.addEventListener('input', updateDiscountHint); discountInput.addEventListener('input', updateDiscountHint); updateDiscountHint();
  /* Editor varian */
  const variantRows = $('variantRows');
  const derivedLabels = ['price', 'discountPrice', 'unit', 'stock', 'barcode'].map(n => slot.querySelector(`[name=${n}]`).closest('label'));
  const addVariantRow = (v = {}) => {
    const row = document.createElement('div');
    row.className = 'variant-row';
    row.dataset.id = v.id || '';
    row.innerHTML = `<input class="v-label" maxlength="40" placeholder="Nama varian, mis. 1 liter" aria-label="Nama varian" value="${escapeHtml(v.label || '')}"><input class="v-price" type="number" min="0" step="100" placeholder="Harga" aria-label="Harga varian" value="${v.price ?? ''}"><input class="v-discount" type="number" min="0" step="100" placeholder="Harga diskon" aria-label="Harga diskon varian" value="${v.discountPrice ?? ''}"><input class="v-stock" type="number" min="0" step="1" placeholder="Stok" aria-label="Stok varian" value="${v.stock ?? 0}"><input class="v-barcode" maxlength="32" autocomplete="off" placeholder="Barcode" aria-label="Barcode varian" value="${escapeHtml(v.barcode || '')}"><button type="button" class="small-action danger v-remove" aria-label="Hapus varian">×</button>`;
    variantRows.append(row);
    syncVariantMode();
  };
  const syncVariantMode = () => {
    const on = variantRows.children.length > 0;
    derivedLabels.forEach(l => { l.hidden = on; l.querySelectorAll('input').forEach(i => { i.disabled = on; }); });
    $('addVariant').disabled = variantRows.children.length >= 8 || packRows.children.length > 0;
    $('addVariant').title = packRows.children.length ? 'Hapus satuan kemasan dulu untuk memakai varian' : '';
    variantRows.classList.toggle('is-empty', !on);
    $('packEditor').hidden = on;
    $('packOffNote').hidden = !on;
  };
  /* Editor satuan kemasan (renceng, dus) */
  const packRows = $('packRows');
  const addPackRow = (k = {}) => {
    const row = document.createElement('div');
    row.className = 'variant-row pack-row';
    row.dataset.id = k.id || '';
    row.innerHTML = `<input class="k-label" maxlength="40" placeholder="Nama kemasan, mis. Renceng" aria-label="Nama kemasan" value="${escapeHtml(k.label || '')}"><input class="k-qty" type="number" min="2" max="10000" step="1" placeholder="Isi" aria-label="Isi kemasan dalam satuan terkecil" value="${k.qty ?? ''}"><input class="k-price" type="number" min="0" step="100" placeholder="Harga (opsional)" aria-label="Harga jual kemasan" value="${k.price ?? ''}"><input class="k-barcode" maxlength="32" autocomplete="off" placeholder="Barcode" aria-label="Barcode kemasan" value="${escapeHtml(k.barcode || '')}"><button type="button" class="small-action danger k-remove" aria-label="Hapus kemasan">×</button>`;
    packRows.append(row);
    syncPackMode();
  };
  const syncPackMode = () => {
    $('addPack').disabled = packRows.children.length >= 4;
    packRows.classList.toggle('is-empty', !packRows.children.length);
    syncVariantMode();
  };
  $('addPack').onclick = () => { addPackRow({}); packRows.lastElementChild.querySelector('.k-label').focus(); };
  packRows.addEventListener('click', e => { if (e.target.closest('.k-remove')) { e.target.closest('.pack-row').remove(); syncPackMode(); } });
  (product?.packs || []).forEach(addPackRow);
  $('addVariant').onclick = () => {
    if (!variantRows.children.length) {
      // Varian pertama diisi dari harga/satuan/stok yang sedang ada di form
      const val = n => slot.querySelector(`[name=${n}]`).value;
      addVariantRow({ label: val('unit').trim(), price: val('price') === '' ? '' : Number(val('price')), discountPrice: val('discountPrice') === '' ? '' : Number(val('discountPrice')), stock: Number(val('stock')) || 0, barcode: val('barcode') });
    }
    addVariantRow({});
    variantRows.lastElementChild.querySelector('.v-label').focus();
  };
  variantRows.addEventListener('click', e => { if (e.target.closest('.v-remove')) { e.target.closest('.variant-row').remove(); syncVariantMode(); } });
  (product?.variants || []).forEach(addVariantRow);
  syncVariantMode();
  $('cancelProduct').onclick = $('cancelProduct2').onclick = () => { slot.innerHTML = ''; };
  // Scanner mengetik kode lalu menekan Enter: jangan sampai form tersimpan sebelum waktunya
  $('productForm').addEventListener('keydown', e => {
    if (e.key === 'Enter' && e.target.matches('input[name=barcode], .v-barcode, .k-barcode')) e.preventDefault();
  });
  $('productForm').onsubmit = async e => {
    e.preventDefault();
    const d = new FormData(e.currentTarget), err = $('productFormError'), submit = e.currentTarget.querySelector('[type=submit]');
    const rows = [...variantRows.children].map(r => ({
      id: r.dataset.id ? Number(r.dataset.id) : undefined,
      label: r.querySelector('.v-label').value.trim(),
      price: r.querySelector('.v-price').value === '' ? NaN : Number(r.querySelector('.v-price').value),
      discountPrice: r.querySelector('.v-discount').value === '' ? null : Number(r.querySelector('.v-discount').value),
      stock: Number(r.querySelector('.v-stock').value) || 0,
      barcode: r.querySelector('.v-barcode').value.trim(),
    }));
    if (rows.some(r => !r.label || !Number.isFinite(r.price))) { err.textContent = 'Setiap varian wajib punya nama dan harga.'; return; }
    const packs = rows.length ? [] : [...packRows.children].map(r => ({
      id: r.dataset.id ? Number(r.dataset.id) : undefined,
      label: r.querySelector('.k-label').value.trim(),
      qty: r.querySelector('.k-qty').value === '' ? NaN : Number(r.querySelector('.k-qty').value),
      price: r.querySelector('.k-price').value === '' ? null : Number(r.querySelector('.k-price').value),
      barcode: r.querySelector('.k-barcode').value.trim(),
    }));
    if (packs.some(k => !k.label || !Number.isInteger(k.qty) || k.qty < 2)) { err.textContent = 'Setiap kemasan wajib punya nama dan isi minimal 2 (mis. Renceng isi 10).'; return; }
    const body = { name: d.get('name').trim(), price: Number(d.get('price') ?? rows[0]?.price ?? 0), discountPrice: d.get('discountPrice') ? Number(d.get('discountPrice')) : null, unit: (d.get('unit') || rows[0]?.label || '').trim(), category: d.get('category'), stock: Number(d.get('stock') ?? 0), emoji: d.get('emoji'), tag: d.get('tag').trim(), description: String(d.get('description') || '').trim(), barcode: String(d.get('barcode') || '').trim(), variants: rows, packs, color: product?.color };
    if (photo.changed) body.image = photo.value;
    submit.disabled = true; err.textContent = '';
    try {
      const res = await adminCall(product ? `/products/${encodeURIComponent(product.id)}` : '/products', { method: product ? 'PUT' : 'POST', body });
      PRODUCTS = product ? PRODUCTS.map(p => p.id === product.id ? res.product : p) : [...PRODUCTS, res.product];
      reconcileCart(); renderCategories(); renderProducts(); renderCart(); renderAdmin();
    } catch (error) { err.textContent = error.message; submit.disabled = false; }
  };
}

async function changeOrderStatus(id, status) {
  try {
    const { order } = await adminCall(`/orders/${encodeURIComponent(id)}`, { method: 'PATCH', body: { status } });
    ORDERS = ORDERS.map(o => o.id === id ? order : o);
    if (status === 'cancelled') await refreshShop().catch(() => {}); // stok dikembalikan server
  } catch (error) { alert(error.message); }
  renderAdmin();
}

$('closeAdmin').addEventListener('click', () => $('adminDialog').close());
$('adminDialog').addEventListener('close', () => {
  stopCashierCamera();
  // Panel admin hanya ada di alamat rahasia; menutupnya berarti kembali ke toko
  if (IS_ADMIN_PAGE) location.href = '/';
});
$('adminLogout').addEventListener('click', async () => {
  try { await adminCall('/logout', { method: 'POST' }); } catch { /* sesi sudah berakhir */ }
  adminUnlocked = false; ORDERS = []; renderAdmin();
});
document.querySelectorAll('.admin-tab').forEach(btn => btn.addEventListener('click', () => {
  adminTab = btn.dataset.adminTab;
  document.querySelectorAll('.admin-tab').forEach(x => x.classList.toggle('active', x === btn));
  renderAdmin();
  // Kasir memakai stok terbaru (bisa saja ada pesanan online yang baru masuk)
  if (adminTab === 'cashier') refreshShop().then(() => { if (adminTab === 'cashier') updateCashier(); }).catch(() => {});
  if (adminTab === 'stockin') { loadStockHistory(); refreshShop().then(() => { if (adminTab === 'stockin') updateStockIn(); }).catch(() => {}); }
}));

function setAdminTab(tab) {
  adminTab = tab;
  document.querySelectorAll('.admin-tab').forEach(x => x.classList.toggle('active', x.dataset.adminTab === tab));
  renderAdmin();
}

$('adminContent').addEventListener('click', async e => {
  const t = e.target.closest('button');
  if (!t) return;
  try {
    if (t.dataset.export === 'csv') exportCsv();
    if (t.dataset.export === 'pdf') exportPdf();
    if (t.dataset.goto) setAdminTab(t.dataset.goto);
    if (t.dataset.order) {
      const order = ORDERS.find(o => o.id === t.dataset.id);
      const ask = t.dataset.order === 'cancelled' ? `Batalkan ${t.dataset.id}? Stok barangnya dikembalikan${order && isStoreSale(order) && order.status === 'paid' ? ' dan penjualan ini tidak lagi dihitung sebagai pendapatan' : ''}.` : null;
      if (!ask || confirm(ask)) await changeOrderStatus(t.dataset.id, t.dataset.order);
    }
    if (t.dataset.receipt) printReceipt(ORDERS.find(o => o.id === t.dataset.receipt));
    if (t.dataset.saleAdd) { addSaleLine(t.dataset.saleAdd); $('cashierInput').value = ''; showCashierResults(''); focusScan('cashierInput'); }
    if (t.dataset.saleInc) addSaleLine(t.dataset.saleInc, 1);
    if (t.dataset.saleDec) addSaleLine(t.dataset.saleDec, -1);
    if (t.dataset.saleDel) { sale.delete(t.dataset.saleDel); updateCashier(); }
    if (t.id === 'cashierSave') await saveSale();
    if (t.id === 'cashierClear' && sale.size && confirm('Kosongkan keranjang kasir?')) { sale.clear(); cashierMessage(''); updateCashier(); }
    if (t.dataset.stockAdd) { addStockLine(t.dataset.stockAdd); $('stockInput').value = ''; showStockResults(''); focusScan('stockInput'); }
    if (t.dataset.stockInc) addStockLine(t.dataset.stockInc, 1);
    if (t.dataset.stockDec) addStockLine(t.dataset.stockDec, -1);
    if (t.dataset.stockDel) { stockIn.delete(t.dataset.stockDel); updateStockIn(); }
    if (t.id === 'stockSave') await saveStockIn();
    if (t.id === 'stockClear' && stockIn.size && confirm('Kosongkan daftar stok masuk?')) { stockIn.clear(); stockMessage(''); updateStockIn(); }
    if (t.id === 'registerCancel') { stockRegister.code = ''; stockMessage(''); renderStockRegister(); focusScan('stockInput'); }
    if (t.id === 'cashierCamera') await startCashierCamera();
    if (t.id === 'cashierCameraStop') stopCashierCamera();
    if (t.dataset.refreshOrders !== undefined) { ORDERS = (await adminCall('/orders')).orders; renderAdmin(); }
    if (t.dataset.delPhoto) {
      if (confirm('Hapus foto toko ini?')) {
        SHOP.profile.photos = (await adminCall(`/profile/photos/${encodeURIComponent(t.dataset.delPhoto)}`, { method: 'DELETE' })).photos;
        renderProfilePhotoGrid(); renderProfile();
      }
    }
    if (t.id === 'addProduct') showProductForm();
    if (t.dataset.editProduct) showProductForm(findProduct(t.dataset.editProduct));
    if (t.dataset.deleteProduct) {
      const p = findProduct(t.dataset.deleteProduct);
      if (p && confirm(`Hapus ${p.name} dari katalog?`)) {
        await adminCall(`/products/${encodeURIComponent(p.id)}`, { method: 'DELETE' });
        PRODUCTS = PRODUCTS.filter(x => x.id !== p.id); cart.delete(p.id);
        renderCategories(); renderProducts(); renderCart(); renderAdmin();
      }
    }
    if (t.id === 'addCategory') {
      const name = prompt('Nama kategori baru:');
      if (name?.trim()) { CATEGORIES = (await adminCall('/categories', { method: 'POST', body: { name: name.trim() } })).categories; renderCategories(); renderAdmin(); }
    }
    if (t.dataset.renameCategory !== undefined) {
      const old = t.dataset.renameCategory, next = prompt('Nama kategori:', old)?.trim();
      if (next && next !== old) {
        const res = await adminCall('/categories', { method: 'PUT', body: { name: old, newName: next } });
        CATEGORIES = res.categories; PRODUCTS = res.products;
        if (selectedCategory === old) selectedCategory = next;
        renderCategories(); renderProducts(); renderCart(); renderAdmin();
      }
    }
    if (t.dataset.deleteCategory !== undefined) {
      const cat = t.dataset.deleteCategory;
      if (confirm(`Hapus kategori “${cat}”?`)) {
        CATEGORIES = (await adminCall(`/categories/${encodeURIComponent(cat)}`, { method: 'DELETE' })).categories;
        if (selectedCategory === cat) selectedCategory = 'Semua';
        renderCategories(); renderProducts(); renderAdmin();
      }
    }
  } catch (error) { if (error.status !== 401) alert(error.message); }
});

$('adminContent').addEventListener('input', e => {
  if (e.target.id === 'adminProductSearch') { adminQuery = e.target.value; updateAdminProductTable(); }
  if (e.target.id === 'cashierInput') { cashierMessage(''); showCashierResults(e.target.value); }
  if (e.target.id === 'cashierCash') { saleForm.cash = e.target.value; updateCashier(); }
  if (e.target.id === 'cashierName') saleForm.name = e.target.value;
  if (e.target.id === 'stockInput') { stockMessage(''); showStockResults(e.target.value); }
  if (e.target.id === 'stockNote') stockInForm.note = e.target.value;
  if (e.target.closest?.('#barcodeRegisterForm') && ['label', 'qty', 'price'].includes(e.target.name)) stockRegister[e.target.name] = e.target.value;
  if (e.target.id === 'cashierNote') saleForm.note = e.target.value;
});
$('adminContent').addEventListener('change', async e => {
  const t = e.target;
  if (t.id === 'adminProductSort') { adminSort = t.value; updateAdminProductTable(); }
  if (t.id === 'adminProductCat') { adminCat = t.value; updateAdminProductTable(); }
  if (t.id === 'orderChannel') { orderChannel = t.value; renderAdmin(); }
  if (t.id === 'receiptWidth') { try { localStorage.setItem(RECEIPT_KEY, t.value); } catch { /* mode privat */ } }
  if (t.name === 'salePayment') { saleForm.payment = t.value; updateCashier(); }
  if (t.closest?.('#barcodeRegisterForm') && ['productId', 'as', 'variantId'].includes(t.name)) {
    stockRegister[t.name] = t.value;
    if (t.name === 'productId') stockRegister.variantId = '';
    renderStockRegister();
  }
  if (t.id === 'profilePhotoInput' && t.files?.[0]) {
    const msg = $('profilePhotoMsg'); msg.textContent = 'Mengunggah foto…';
    try {
      const image = await compressProductPhoto(t.files[0], 1400, 0.8);
      SHOP.profile.photos = (await adminCall('/profile/photos', { method: 'POST', body: { image } })).photos;
      msg.textContent = ''; renderProfilePhotoGrid(); renderProfile();
    } catch (error) { msg.textContent = error.message; }
    t.value = '';
  }
});

$('adminContent').addEventListener('submit', async e => {
  const f = e.target;
  e.preventDefault();
  const data = new FormData(f);
  try {
    if (f.id === 'cashierScanForm') {
      cashierLookup($('cashierInput').value);
    } else if (f.id === 'stockScanForm') {
      stockInLookup($('stockInput').value);
    } else if (f.id === 'barcodeRegisterForm') {
      await saveBarcodeRegister();
    } else if (f.id === 'ownerAuthForm') {
      const err = $('ownerAuthError'); err.textContent = '';
      try {
        await api('/admin/login', { method: 'POST', body: { password: data.get('password') } });
        adminUnlocked = true; adminTab = 'overview';
        document.querySelectorAll('.admin-tab').forEach(tab => tab.classList.toggle('active', tab.dataset.adminTab === 'overview'));
        ORDERS = (await adminCall('/orders')).orders;
        renderAdmin();
      } catch (error) { err.textContent = error.message; }
    } else if (f.id === 'settingsForm') {
      const res = await adminCall('/settings', { method: 'PUT', body: { shopName: data.get('shopName'), whatsapp: data.get('whatsapp'), profile: { description: data.get('description'), address: data.get('address'), hours: data.get('hours'), mapsUrl: data.get('mapsUrl') } } });
      SHOP = { ...SHOP, ...res.shop };
      document.title = `${SHOP.name} — Belanja kebutuhan harian`;
      renderProfile(); renderAdmin(); alert('Pengaturan dan profil warung tersimpan.');
    } else if (f.id === 'changeOwnerPassword') {
      const out = $('passwordChangeResult');
      try {
        await adminCall('/password', { method: 'POST', body: { current: data.get('current'), next: data.get('next') } });
        f.reset(); out.textContent = 'Kata sandi berhasil diperbarui.';
      } catch (error) { out.textContent = error.message; }
    }
  } catch (error) { if (error.status !== 401) alert(error.message); }
});


/* ---------- Profil toko ---------- */
function storefrontSvg() {
  const name = escapeHtml(SHOP.name || 'Toko');
  const stripes = Array.from({ length: 8 }, (_, i) => `<path d="M${60 + i * 50} 104h50v32a25 25 0 0 1-50 0z" fill="${i % 2 ? '#ffffff' : '#c8202f'}" stroke="#f1c9c9" stroke-width="1"/>`).join('');
  return `<svg viewBox="0 0 520 340" role="img" aria-label="Ilustrasi bagian depan toko" xmlns="http://www.w3.org/2000/svg"><circle cx="260" cy="170" r="150" fill="#fbdcdc"/><ellipse cx="260" cy="304" rx="235" ry="17" fill="#f1cccc"/><rect x="80" y="96" width="360" height="206" rx="6" fill="#fffaf7" stroke="#f1c9c9"/><rect x="150" y="34" width="220" height="58" rx="9" fill="#a5121f"/><text x="260" y="72" text-anchor="middle" fill="#ffffff" font-family="Georgia,serif" font-size="24" font-weight="700" textLength="190" lengthAdjust="spacingAndGlyphs">${name}</text>${stripes}<rect x="104" y="188" width="140" height="100" rx="5" fill="#fff1ef" stroke="#e8b6bb" stroke-width="2"/><path d="M104 222h140M104 254h140" stroke="#e8b6bb" stroke-width="2"/><g><rect x="116" y="198" width="22" height="24" rx="3" fill="#f2b134"/><rect x="144" y="202" width="20" height="20" rx="3" fill="#c8202f"/><rect x="170" y="196" width="26" height="26" rx="3" fill="#7da474"/><rect x="204" y="204" width="24" height="18" rx="3" fill="#e2525c"/><rect x="118" y="232" width="28" height="22" rx="3" fill="#7da474"/><rect x="154" y="236" width="22" height="18" rx="3" fill="#f2b134"/><circle cx="196" cy="244" r="10" fill="#c8202f"/><rect x="214" y="234" width="20" height="20" rx="3" fill="#e2525c"/><rect x="118" y="264" width="34" height="24" rx="3" fill="#f5d4a2"/><rect x="160" y="266" width="24" height="22" rx="3" fill="#c8202f"/><circle cx="206" cy="277" r="11" fill="#f2b134"/></g><rect x="290" y="176" width="100" height="126" rx="5" fill="#8e1220"/><rect x="302" y="188" width="76" height="52" rx="3" fill="#ffd9dc" opacity=".75"/><circle cx="372" cy="262" r="5" fill="#f2b134"/><rect x="316" y="250" width="48" height="20" rx="4" fill="#ffffff"/><text x="340" y="265" text-anchor="middle" fill="#c8202f" font-family="Arial,sans-serif" font-size="12" font-weight="800">BUKA</text><rect x="408" y="262" width="26" height="30" rx="4" fill="#c8202f"/><path d="M421 262c-12-14-12-26 0-36 12 10 12 22 0 36z" fill="#7da474"/><path d="M60 300h400" stroke="#e8b6bb" stroke-width="3" stroke-linecap="round"/><path d="M52 52l8 8M60 52l-8 8" stroke="#f2b134" stroke-width="3" stroke-linecap="round"/><path d="M462 70l7 7M469 70l-7 7" stroke="#f2b134" stroke-width="3" stroke-linecap="round"/></svg>`;
}
function mapsLink() {
  const p = SHOP.profile || {};
  if (p.mapsUrl) return p.mapsUrl;
  if (p.address) return `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(p.address)}`;
  return '';
}
function prettyPhone(n) {
  const m = /^62(\d{3})(\d{4})(\d{2,7})$/.exec(n || '');
  return m ? `+62 ${m[1]}-${m[2]}-${m[3]}` : (n ? `+${n}` : '');
}
function renderProfile() {
  const box = $('profileContent');
  if (!box) return;
  const p = SHOP.profile || { description: '', address: '', hours: '', mapsUrl: '', photos: [] };
  const photos = p.photos || [];
  const main = photos.length
    ? `<img class="profile-main" id="profileMain" src="${escapeHtml(photos[0])}" alt="Foto ${escapeHtml(SHOP.name)}" loading="lazy">`
    : `<div class="profile-main profile-illustration">${storefrontSvg()}<span class="profile-ph-note">Foto toko akan tampil di sini</span></div>`;
  const thumbs = photos.length > 1
    ? `<div class="profile-thumbs">${photos.map((u, i) => `<button type="button" class="profile-thumb ${i === 0 ? 'active' : ''}" data-photo="${escapeHtml(u)}" aria-label="Lihat foto ${i + 1}"><img src="${escapeHtml(u)}" alt="" loading="lazy"></button>`).join('')}</div>` : '';
  const map = mapsLink();
  const wa = SHOP.whatsappNumber ? `https://wa.me/${SHOP.whatsappNumber}` : '';
  box.innerHTML = `<div class="profile-gallery">${main}${thumbs}</div><div class="profile-card"><span class="eyebrow">PROFIL TOKO</span><h2>${escapeHtml(SHOP.name)}</h2>${p.description ? `<p class="profile-desc">${escapeHtml(p.description)}</p>` : ''}<dl class="profile-facts"><div><dt>Alamat</dt><dd>${p.address ? escapeHtml(p.address) : '<span class="muted">Alamat toko belum diisi</span>'}</dd></div><div><dt>Jam buka</dt><dd>${p.hours ? escapeHtml(p.hours) : '<span class="muted">Belum diisi</span>'}</dd></div><div><dt>Pengantaran</dt><dd>Setiap hari 07.00–21.00 · ongkir ${formatPrice(SHOP.shippingFee).replace(/Rp\s+/, 'Rp')} satu kecamatan</dd></div>${SHOP.whatsappNumber ? `<div><dt>WhatsApp</dt><dd>${escapeHtml(prettyPhone(SHOP.whatsappNumber))}</dd></div>` : ''}</dl><div class="profile-actions">${map ? `<a class="button button-dark" href="${escapeHtml(map)}" target="_blank" rel="noopener noreferrer">Lihat di Google Maps <span>↗</span></a>` : ''}${wa ? `<a class="button button-ghost" href="${escapeHtml(wa)}" target="_blank" rel="noopener noreferrer">Chat WhatsApp <span>→</span></a>` : ''}</div></div>`;
}
document.addEventListener('click', e => {
  const t = e.target.closest('.profile-thumb');
  if (!t) return;
  const main = $('profileMain');
  if (main) main.src = t.dataset.photo;
  document.querySelectorAll('.profile-thumb').forEach(x => x.classList.toggle('active', x === t));
});

/* ---------- Mulai ---------- */
async function init() {
  $('year').textContent = new Date().getFullYear();
  $('productGrid').innerHTML = '<div class="load-error">Memuat barang…</div>';
  try {
    await loadShop();
  } catch (error) {
    $('productGrid').innerHTML = `<div class="load-error"><b>Barang belum bisa dimuat</b>${escapeHtml(error.message)}<br><button class="button button-dark" id="retryLoad" type="button">Coba lagi</button></div>`;
    if (IS_ADMIN_PAGE) openAdmin();
    return;
  }
  renderCategories(); renderProducts(); renderCart(); renderProfile();
  if (IS_ADMIN_PAGE) openAdmin();
}

// Perbarui stok bila pembeli kembali ke halaman setelah beberapa saat
document.addEventListener('visibilitychange', () => {
  if (!document.hidden && PRODUCTS.length && Date.now() - lastShopLoad > 60_000) refreshShop().catch(() => {});
});

init();
