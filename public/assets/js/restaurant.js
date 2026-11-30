/**
 * ============================================================================
 * SCR-02 レストラン詳細画面（店舗情報・Google マップ連携・URLコピー・レビューCRUD）
 * ============================================================================
 * 【構成】
 * 1. loadRestaurant() : ?id={id} で対象 1 店舗のみを軽量取得しヘッダーバナーを描画。
 * 2. loadReviews()    : /api/reviews.php?restaurant_id={id} から全レビューを取得し、
 *                       ソート・星/写真/自分/キーワード絞り込み＋2列カード＋共通ページング描画。
 * 3. モーダル群       : レビュー投稿・レビュー編集（本人のみ）・店舗編集（管理者のみ）・
 *                       写真ライトボックス拡大モーダル（統一サイズ枠）。
 *
 * 【セキュリティ方針】
 * - すべてのテキスト描画は createElement + textContent（改行のみ <br> 要素で表現）。
 * - 編集/削除ボタンの表示制御は window.AUTH に基づき、サーバー API 側でも二重認可。
 */

const GRADIENTS = [
  'linear-gradient(135deg, #1a0533 0%, #3d1a6e 100%)',
  'linear-gradient(135deg, #1a0a00 0%, #7a3200 100%)',
  'linear-gradient(135deg, #00171a 0%, #006070 100%)',
  'linear-gradient(135deg, #0d1a00 0%, #3a5e00 100%)',
];

if (typeof window.t !== 'function') {
  window.t = k => k;
}

function isEn() {
  return window.LOCALE === 'en';
}

function csrfHeaders() {
  const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
  return { 'X-CSRF-TOKEN': token, 'Accept': 'application/json' };
}

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined && text !== null) node.textContent = text;
  return node;
}

function appendTextWithBreaks(parent, text) {
  const lines = String(text || '').split('\n');
  lines.forEach((line, i) => {
    if (i > 0) parent.appendChild(document.createElement('br'));
    parent.appendChild(document.createTextNode(line));
  });
}

// ─── URLパラメータ ────────────────────────────────────────────────────────────
const params = new URLSearchParams(window.location.search);
const restaurantId = params.get('id');
if (!restaurantId) window.location.href = '/foodlog/';

const today = new Date().toISOString().split('T')[0];
const rvDateInput = document.getElementById('rv-date');
if (rvDateInput) rvDateInput.value = today;

let currentRestaurant = null;
let restaurantList = [];

const REVIEWS_PER_PAGE = 10;
let allReviews = [];
let currentPage = 1;
const reviewFilters = {
  sort: 'date_desc',
  rating: 'all',
  photoOnly: false,
  myOnly: false,
  keyword: ''
};

function notify(msg, type = 'info') {
  if (typeof window.showToast === 'function') {
    window.showToast(msg, type);
  }
}

const AVATAR_COLORS = ['#ff6b35', '#7c3aed', '#06b6d4', '#22c55e', '#f59e0b', '#ec4899', '#3b82f6'];

function buildAuthorAvatar(rv) {
  if (rv.member_avatar) {
    const img = el('img', 'avatar-img avatar-xs');
    img.src = `/foodlog/${rv.member_avatar}`;
    img.alt = '';
    return img;
  }
  const initial = String(rv.member_nickname || 'U').trim().charAt(0).toUpperCase() || 'U';
  const span = el('span', 'avatar-initial avatar-xs', initial);
  span.style.background = AVATAR_COLORS[(Number(rv.member_id) || 0) % AVATAR_COLORS.length];
  return span;
}

// ─── レストラン情報の読み込み ─────────────────────────────────────────────────
async function loadRestaurant() {
  const res = await fetch(`/foodlog/api/restaurants.php?id=${encodeURIComponent(restaurantId)}`);
  if (!res.ok) {
    document.getElementById('detail-name').textContent = t('レストランが見つかりません');
    return;
  }
  const r = await res.json();
  if (!r || !r.id) {
    document.getElementById('detail-name').textContent = t('レストランが見つかりません');
    return;
  }
  currentRestaurant = r;
  renderRestaurantInfo(r);
}

function renderRestaurantInfo(r) {
  document.title = r.name + ' — FoodLog';
  document.getElementById('detail-category').textContent = r.category || '';
  const metaWrap = document.getElementById('detail-meta-tags');
  if (metaWrap) {
    metaWrap.replaceChildren();
    if (r.area) metaWrap.appendChild(el('span', 'meta-tag', `📍 ${r.area}`));
    if (r.price_range) metaWrap.appendChild(el('span', 'meta-tag', `💴 ${r.price_range}`));
  }
  document.getElementById('detail-name').textContent = r.name;
  document.getElementById('detail-desc').textContent = r.description || '';
  const detailAddress = document.getElementById('detail-address');
  if (r.address && detailAddress) {
    detailAddress.textContent = `🗺️ ${r.address} (${t('Google マップで開く')})`;
    detailAddress.href = `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(r.address)}`;
    detailAddress.title = t('Google マップで開く');
    detailAddress.style.display = 'inline-flex';
  } else if (detailAddress) {
    detailAddress.style.display = 'none';
  }

  const idx = (Number(r.id) || 0);
  const bannerImg = document.getElementById('banner-img');
  const placeholder = document.getElementById('banner-placeholder');

  if (r.image) {
    bannerImg.src = `/foodlog/${r.image}`;
    bannerImg.alt = r.name;
    bannerImg.style.display = 'block';
    placeholder.style.display = 'none';
    bannerImg.onerror = () => {
      bannerImg.style.display = 'none';
      showPlaceholder(idx);
    };
  } else {
    bannerImg.style.display = 'none';
    showPlaceholder(idx);
  }

  renderFavoriteButton(r);
}

function setupShareButton() {
  const copyBtn = document.getElementById('copy-url-btn');
  if (!copyBtn || copyBtn.dataset.bound) return;
  copyBtn.dataset.bound = '1';
  copyBtn.addEventListener('click', async () => {
    const url = window.location.href;
    try {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        await navigator.clipboard.writeText(url);
      } else {
        const tmp = document.createElement('input');
        tmp.value = url;
        document.body.appendChild(tmp);
        tmp.select();
        document.execCommand('copy');
        tmp.remove();
      }
      notify(t('URLをコピーしました！'), 'success');
    } catch {
      notify(t('コピーに失敗しました。'), 'error');
    }
  });
}

function renderFavoriteButton(r) {
  const favBtn = document.getElementById('detail-fav-btn');
  if (!favBtn || !r) return;
  const isFav = Boolean(r.is_favorited);
  favBtn.classList.toggle('favorited', isFav);
  favBtn.textContent = isFav ? t('❤️ お気に入り済') : t('🤍 お気に入り');

  if (!favBtn.dataset.bound) {
    favBtn.dataset.bound = '1';
    favBtn.addEventListener('click', async () => {
      const loggedIn = Boolean(window.AUTH && window.AUTH.loggedIn);
      if (!loggedIn) {
        if (confirm(t('お気に入り登録にはログインが必要です。ログイン画面へ移動しますか？'))) {
          location.href = '/foodlog/login';
        }
        return;
      }
      favBtn.disabled = true;
      const res = await fetch('/foodlog/api/favorites.php', {
        method: 'POST',
        headers: { ...csrfHeaders(), 'Content-Type': 'application/json' },
        body: JSON.stringify({ restaurant_id: currentRestaurant.id }),
      });
      favBtn.disabled = false;
      if (!res.ok) return;
      const data = await res.json();
      currentRestaurant.is_favorited = data.favorited;
      renderFavoriteButton(currentRestaurant);
      notify(data.favorited ? t('お気に入りに追加しました。') : t('お気に入りから解除しました。'), data.favorited ? 'success' : 'info');
    });
  }
}

function showPlaceholder(idx) {
  const elPlaceholder = document.getElementById('banner-placeholder');
  elPlaceholder.style.background = GRADIENTS[idx % GRADIENTS.length];
  elPlaceholder.style.display = 'flex';
  elPlaceholder.textContent = '🍽️';
}

// ─── レビューの読み込み・描画 ─────────────────────────────────────────────────
async function loadReviews() {
  const res = await fetch(`/foodlog/api/reviews.php?restaurant_id=${encodeURIComponent(restaurantId)}`);
  allReviews = await res.json();
  currentPage = 1;
  renderReviews();
}

function getAverageRating(reviews) {
  const rated = reviews.filter(rv => Number(rv.rating) > 0);
  if (!rated.length) return null;
  const sum = rated.reduce((acc, rv) => acc + Number(rv.rating), 0);
  return (sum / rated.length).toFixed(1);
}

function hasActiveReviewFilters() {
  return reviewFilters.rating !== 'all' ||
    reviewFilters.photoOnly ||
    reviewFilters.myOnly ||
    reviewFilters.keyword.trim() !== '';
}

function resetReviewFilters() {
  reviewFilters.sort = 'date_desc';
  reviewFilters.rating = 'all';
  reviewFilters.photoOnly = false;
  reviewFilters.myOnly = false;
  reviewFilters.keyword = '';

  const sortEl = document.getElementById('review-sort');
  const ratingEl = document.getElementById('review-rating-filter');
  const photoBtn = document.getElementById('review-photo-only');
  const myBtn = document.getElementById('review-my-only');
  const kwEl = document.getElementById('review-keyword');
  if (sortEl) sortEl.value = 'date_desc';
  if (ratingEl) ratingEl.value = 'all';
  if (photoBtn) { photoBtn.classList.remove('active'); photoBtn.setAttribute('aria-pressed', 'false'); }
  if (myBtn) { myBtn.classList.remove('active'); myBtn.setAttribute('aria-pressed', 'false'); }
  if (kwEl) kwEl.value = '';

  currentPage = 1;
  renderReviews();
}

function getFilteredAndSortedReviews() {
  const loggedIn = Boolean(window.AUTH && window.AUTH.loggedIn);
  const userId   = window.AUTH ? window.AUTH.userId : null;
  const kw       = reviewFilters.keyword.trim().toLowerCase();

  const filtered = allReviews.filter(rv => {
    const rating = Number(rv.rating || 0);
    if (reviewFilters.rating === '5' && rating !== 5) return false;
    if (reviewFilters.rating === '4' && rating < 4) return false;
    if (reviewFilters.rating === '3' && rating < 3) return false;
    if (reviewFilters.rating === '2' && (rating === 0 || rating > 2)) return false;

    if (reviewFilters.photoOnly && !rv.image) return false;

    if (reviewFilters.myOnly) {
      if (!loggedIn || userId === null || rv.member_id === null || Number(rv.member_id) !== Number(userId)) {
        return false;
      }
    }

    if (kw) {
      const hay = `${rv.order_details || ''} ${rv.impression || ''} ${rv.member_nickname || ''}`.toLowerCase();
      if (!hay.includes(kw)) return false;
    }

    return true;
  });

  filtered.sort((a, b) => {
    const dateA = a.date || '';
    const dateB = b.date || '';
    const rateA = Number(a.rating || 0);
    const rateB = Number(b.rating || 0);
    const idA   = Number(a.id || 0);
    const idB   = Number(b.id || 0);

    const likesA = Number(a.likes_count || 0);
    const likesB = Number(b.likes_count || 0);

    switch (reviewFilters.sort) {
      case 'date_asc':
        return dateA.localeCompare(dateB) || (idA - idB);
      case 'rating_desc':
        return (rateB - rateA) || dateB.localeCompare(dateA) || (idB - idA);
      case 'rating_asc':
        return (rateA - rateB) || dateB.localeCompare(dateA) || (idB - idA);
      case 'likes_desc':
        return (likesB - likesA) || dateB.localeCompare(dateA) || (idB - idA);
      case 'date_desc':
      default:
        return dateB.localeCompare(dateA) || (idB - idA);
    }
  });

  return filtered;
}

function renderReviews() {
  const list = document.getElementById('reviews-list');
  const allTotal = allReviews.length;
  const filtered = getFilteredAndSortedReviews();
  const total = filtered.length;
  const totalPages = Math.max(1, Math.ceil(total / REVIEWS_PER_PAGE));
  if (currentPage > totalPages) currentPage = totalPages;
  if (currentPage < 1) currentPage = 1;

  const start = (currentPage - 1) * REVIEWS_PER_PAGE;
  const pageReviews = filtered.slice(start, start + REVIEWS_PER_PAGE);

  const avg = getAverageRating(allReviews);
  const filteredActive = hasActiveReviewFilters();
  const badge = document.getElementById('review-count-badge');
  if (badge) {
    if (!allTotal) {
      badge.textContent = isEn() ? '0 Reviews' : '0件';
    } else if (filteredActive) {
      const unit = isEn() ? `${total} / ${allTotal} Reviews` : `${total} / ${allTotal}件`;
      badge.textContent = (avg ? `★ ${avg}\u00A0\u00A0\u00A0\u00A0` : '') + unit;
    } else {
      const unit = isEn()
        ? `${allTotal} ${allTotal === 1 ? 'Review' : 'Reviews'}`
        : `${allTotal}件`;
      badge.textContent = (avg ? `★ ${avg}\u00A0\u00A0\u00A0\u00A0` : '') + unit;
    }
  }

  const resetBtn = document.getElementById('review-filter-reset');
  if (resetBtn) {
    resetBtn.style.display = (filteredActive || reviewFilters.sort !== 'date_desc') ? '' : 'none';
  }

  list.replaceChildren();

  if (!allTotal) {
    const empty = el('div', 'reviews-empty');
    empty.append(el('div', 'empty-icon', '📋'), el('p', '', t('まだレビューがありません。')));
    list.appendChild(empty);
    return;
  }

  if (!total) {
    const empty = el('div', 'reviews-empty');
    empty.append(el('div', 'empty-icon', '🔍'), el('p', '', t('条件に一致するレビューがありません。')));
    const clearBtn = el('button', 'review-toggle-btn', t('条件をリセット'));
    clearBtn.type = 'button';
    clearBtn.style.marginTop = '0.75rem';
    clearBtn.addEventListener('click', resetReviewFilters);
    empty.appendChild(clearBtn);
    list.appendChild(empty);
    return;
  }

  const loggedIn = Boolean(window.AUTH && window.AUTH.loggedIn);
  const isAdmin  = Boolean(window.AUTH && window.AUTH.isAdmin);
  const userId   = window.AUTH ? window.AUTH.userId : null;

  const columns = el('div', 'reviews-columns');
  const colLeft = el('div', 'reviews-col');
  const colRight = el('div', 'reviews-col');
  columns.append(colLeft, colRight);
  list.appendChild(columns);

  pageReviews.forEach((rv, idx) => {
    const stars = rv.rating ? '⭐'.repeat(Number(rv.rating)) : '';
    const dObj = new Date(rv.date + 'T00:00:00');
    const formatted = `${dObj.getFullYear()}/${String(dObj.getMonth() + 1).padStart(2, '0')}/${String(dObj.getDate()).padStart(2, '0')}`;

    const isOwner = loggedIn && userId !== null && rv.member_id !== null && Number(rv.member_id) === Number(userId);
    const canEdit = isOwner;
    const canDelete = isOwner || isAdmin;

    const item = el('div', 'review-item');

    const header = el('div', 'review-item-header');
    const leftMeta = el('div');
    leftMeta.style.cssText = 'display:flex;align-items:center;gap:0.6rem;flex-wrap:wrap;';
    leftMeta.appendChild(el('div', 'review-date', `📅 ${formatted}`));
    if (rv.member_nickname) {
      if (rv.member_id) {
        const authorLink = el('a', 'review-author review-author-link');
        authorLink.href = `/foodlog/users/${encodeURIComponent(rv.member_id)}`;
        authorLink.title = isEn()
          ? `View ${rv.member_nickname}'s review history`
          : `${rv.member_nickname} のレビュー履歴を見る`;
        authorLink.append(buildAuthorAvatar(rv), el('span', '', rv.member_nickname));
        leftMeta.appendChild(authorLink);
      } else {
        const authorSpan = el('span', 'review-author');
        authorSpan.append(buildAuthorAvatar(rv), el('span', '', rv.member_nickname));
        leftMeta.appendChild(authorSpan);
      }
    }

    const actions = el('div');
    actions.style.cssText = 'display:flex;gap:6px;';
    if (canEdit) {
      const editBtn = el('button', 'review-edit', '✏️');
      editBtn.type = 'button';
      editBtn.title = t('編集');
      editBtn.dataset.id = rv.id;
      editBtn.dataset.date = rv.date;
      editBtn.dataset.order = rv.order_details || '';
      editBtn.dataset.impression = rv.impression || '';
      editBtn.dataset.rating = rv.rating || '';
      editBtn.dataset.image = rv.image || '';
      editBtn.addEventListener('click', () => openEditReviewModal(editBtn.dataset));
      actions.appendChild(editBtn);
    }
    if (canDelete) {
      const delBtn = el('button', 'review-delete', '🗑');
      delBtn.type = 'button';
      delBtn.title = t('削除');
      delBtn.dataset.id = rv.id;
      delBtn.addEventListener('click', () => deleteReview(delBtn.dataset.id));
      actions.appendChild(delBtn);
    }

    header.append(leftMeta, actions);
    item.appendChild(header);

    if (stars) {
      const starsEl = el('div', '', stars);
      starsEl.style.cssText = 'font-size:0.9rem;margin-bottom:0.5rem;';
      item.appendChild(starsEl);
    }

    if (rv.image) {
      const img = el('img', 'review-photo');
      img.src = `/foodlog/${rv.image}`;
      img.alt = 'Review photo';
      img.title = t('クリックして拡大');
      img.addEventListener('click', () => {
        const caption = rv.order_details ? `🍽️ ${rv.order_details}` : '';
        openPhotoLightbox(img.src, caption);
      });
      item.appendChild(img);
    }

    const orderEl = el('div', 'review-order');
    appendTextWithBreaks(orderEl, rv.order_details);
    item.appendChild(orderEl);

    const impEl = el('div', 'review-impression');
    appendTextWithBreaks(impEl, rv.impression);
    item.appendChild(impEl);

    const rvFooter = el('div', 'review-footer');
    const likeCount = Number(rv.likes_count || 0);
    const isLiked = Boolean(rv.is_liked);
    const likeBtn = el('button', `review-like-btn ${isLiked ? 'liked' : ''}`.trim(), `${t('👍 役に立った')} (${likeCount})`);
    likeBtn.type = 'button';
    likeBtn.title = loggedIn ? (isLiked ? t('取り消す') : t('役に立った！')) : t('ログインして「役に立った」を押せます');
    likeBtn.addEventListener('click', async () => {
      if (!loggedIn) {
        if (confirm(t('「役に立った」を押すにはログインが必要です。ログイン画面へ移動しますか？'))) {
          location.href = '/foodlog/login';
        }
        return;
      }
      likeBtn.disabled = true;
      const res = await fetch('/foodlog/api/review-likes.php', {
        method: 'POST',
        headers: { ...csrfHeaders(), 'Content-Type': 'application/json' },
        body: JSON.stringify({ review_id: rv.id }),
      });
      likeBtn.disabled = false;
      if (!res.ok) return;
      const data = await res.json();
      rv.is_liked = data.liked;
      rv.likes_count = data.likes_count;
      likeBtn.classList.toggle('liked', rv.is_liked);
      likeBtn.textContent = `${t('👍 役に立った')} (${rv.likes_count})`;
    });
    rvFooter.appendChild(likeBtn);
    item.appendChild(rvFooter);

    (idx % 2 === 0 ? colLeft : colRight).appendChild(item);
  });

  // 共通ページネーションUI
  if (typeof window.renderPagination === 'function') {
    window.renderPagination(list, {
      currentPage,
      totalPages,
      onPageChange: p => {
        currentPage = p;
        renderReviews();
      },
    });
  }
}

async function deleteReview(id) {
  const res = await fetch(`/foodlog/api/reviews.php?id=${encodeURIComponent(id)}`, {
    method: 'DELETE',
    headers: csrfHeaders(),
  });
  if (!res.ok) {
    notify(t('削除権限がありません。'), 'error');
    return;
  }
  notify(t('レビューを削除しました。'), 'info');
  loadReviews();
}

// ─── レビュー投稿モーダル ─────────────────────────────────────────────────────
const addReviewModal = document.getElementById('add-review-modal');
const addReviewBtn   = document.getElementById('add-review-btn');
const cancelAddReviewBtn = document.getElementById('cancel-add-review-btn');
const reviewForm     = document.getElementById('review-form');

function closeAddReviewModal() {
  if (!addReviewModal) return;
  addReviewModal.classList.remove('open');
  reviewForm.reset();
  if (rvDateInput) rvDateInput.value = today;
  const preview = document.getElementById('rv-image-preview');
  const placeholder = document.getElementById('rv-upload-placeholder');
  if (preview) preview.style.display = 'none';
  if (placeholder) placeholder.style.display = 'flex';
  setupCharCounter('rv-order', 'order-count');
  setupCharCounter('rv-impression', 'impression-count');
}

if (addReviewModal && addReviewBtn) {
  addReviewBtn.addEventListener('click', () => {
    if (rvDateInput && !rvDateInput.value) rvDateInput.value = today;
    addReviewModal.classList.add('open');
    document.getElementById('rv-order').focus();
  });
  if (cancelAddReviewBtn) cancelAddReviewBtn.addEventListener('click', closeAddReviewModal);
  addReviewModal.addEventListener('click', e => { if (e.target === addReviewModal) closeAddReviewModal(); });
}

if (reviewForm) {
  reviewForm.addEventListener('submit', async e => {
    e.preventDefault();
    const date       = document.getElementById('rv-date').value;
    const order      = document.getElementById('rv-order').value.trim();
    const impression = document.getElementById('rv-impression').value.trim();
    if (!date || !order || !impression) return;

    const btn = e.target.querySelector('button[type="submit"]');
    btn.textContent = t('保存中…'); btn.disabled = true;

    const formData = new FormData(e.target);
    formData.append('restaurant_id', restaurantId);

    const res = await fetch('/foodlog/api/reviews.php', {
      method: 'POST',
      headers: csrfHeaders(),
      body: formData,
    });

    btn.textContent = t('投稿する'); btn.disabled = false;

    if (!res.ok) {
      notify(t('レビューの保存に失敗しました。ログイン状態を確認してください。'), 'error');
      return;
    }

    closeAddReviewModal();
    notify(t('レビューを投稿しました！'), 'success');
    loadReviews();
  });
}

// ─── 画像アップロードエリア共通処理 ──────────────────────────────────────────
function setupUploadArea(areaId, placeholderId, previewId, inputId) {
  const area = document.getElementById(areaId);
  if (!area) return;
  const placeholder = document.getElementById(placeholderId);
  const preview     = document.getElementById(previewId);
  const input       = document.getElementById(inputId);

  area.addEventListener('click', () => input.click());
  area.addEventListener('dragover', e => { e.preventDefault(); area.style.borderColor = 'var(--accent)'; });
  area.addEventListener('dragleave', () => { area.style.borderColor = ''; });
  area.addEventListener('drop', e => {
    e.preventDefault(); area.style.borderColor = '';
    const file = e.dataTransfer.files[0];
    if (file) showImagePreview(file, placeholder, preview);
    const dt = new DataTransfer(); dt.items.add(file);
    input.files = dt.files;
  });
  input.addEventListener('change', () => {
    if (input.files[0]) showImagePreview(input.files[0], placeholder, preview);
  });
}

function showImagePreview(file, placeholder, preview) {
  const reader = new FileReader();
  reader.onload = e => {
    preview.src = e.target.result;
    preview.style.display = 'block';
    placeholder.style.display = 'none';
  };
  reader.readAsDataURL(file);
}

// ─── レストラン削除（詳細ページ）────────────────────────────────────────────
const deleteRestaurantBtn = document.getElementById('delete-restaurant-btn');
if (deleteRestaurantBtn) {
  deleteRestaurantBtn.addEventListener('click', async () => {
    const name = currentRestaurant ? currentRestaurant.name : (isEn() ? 'this restaurant' : 'このレストラン');
    const delMsg = isEn()
      ? `Delete "${name}"?\nAll reviews for this restaurant will also be deleted.`
      : `「${name}」を削除しますか？\nすべてのレビューも削除されます。`;
    if (!confirm(delMsg)) return;
    deleteRestaurantBtn.textContent = t('削除中…'); deleteRestaurantBtn.disabled = true;
    const res = await fetch(`/foodlog/api/restaurants.php?id=${encodeURIComponent(restaurantId)}`, {
      method: 'DELETE',
      headers: csrfHeaders(),
    });
    if (!res.ok) {
      notify(t('削除権限がありません。'), 'error');
      deleteRestaurantBtn.textContent = t('🗑 店舗を削除'); deleteRestaurantBtn.disabled = false;
      return;
    }
    window.location.href = '/foodlog/';
  });
}

// ─── 編集モーダル（レストラン）────────────────────────────────────────────────
const editModal   = document.getElementById('edit-modal');
const editInfoBtn = document.getElementById('edit-info-btn');
const cancelEditBtn = document.getElementById('cancel-edit-btn');
const editRestaurantForm = document.getElementById('edit-restaurant-form');

if (editModal && editInfoBtn) {
  editInfoBtn.addEventListener('click', () => {
    if (!currentRestaurant) return;

    document.getElementById('edit-name').value     = currentRestaurant.name || '';
    document.getElementById('edit-category').value = currentRestaurant.category || '';
    const editAreaEl = document.getElementById('edit-area');
    if (editAreaEl) editAreaEl.value = currentRestaurant.area || '';
    const editPriceEl = document.getElementById('edit-price');
    if (editPriceEl) editPriceEl.value = currentRestaurant.price_range || '';
    document.getElementById('edit-desc').value     = currentRestaurant.description || '';
    document.getElementById('edit-address').value  = currentRestaurant.address || '';

    setupCharCounter('edit-name', 'edit-name-count');
    setupCharCounter('edit-category', 'edit-category-count');
    setupCharCounter('edit-desc', 'edit-desc-count');
    setupCharCounter('edit-address', 'edit-address-count');

    const preview     = document.getElementById('edit-image-preview');
    const placeholder = document.getElementById('edit-upload-placeholder');
    if (currentRestaurant.image) {
      preview.src = `/foodlog/${currentRestaurant.image}`;
      preview.style.display = 'block';
      placeholder.style.display = 'none';
    } else {
      preview.style.display = 'none';
      placeholder.style.display = 'flex';
    }

    editModal.classList.add('open');
    document.getElementById('edit-name').focus();
  });

  if (cancelEditBtn) cancelEditBtn.addEventListener('click', closeEditModal);
  editModal.addEventListener('click', e => { if (e.target === editModal) closeEditModal(); });
}

function closeEditModal() {
  if (!editModal) return;
  editModal.classList.remove('open');
  editRestaurantForm.reset();
  document.getElementById('edit-image-preview').style.display = 'none';
  document.getElementById('edit-upload-placeholder').style.display = 'flex';
}

if (editRestaurantForm) {
  editRestaurantForm.addEventListener('submit', async e => {
    e.preventDefault();
    const btn = e.target.querySelector('button[type="submit"]');
    btn.textContent = t('保存中…'); btn.disabled = true;

    const formData = new FormData(e.target);
    const res = await fetch(`/foodlog/api/restaurants.php?id=${encodeURIComponent(restaurantId)}`, {
      method: 'POST',
      headers: csrfHeaders(),
      body: formData,
    });

    btn.textContent = t('変更を保存'); btn.disabled = false;

    if (!res.ok) {
      if (res.status === 401 || res.status === 403) {
        notify(t('更新権限がありません。'), 'error');
      } else if (res.status === 422) {
        const errData = await res.json().catch(() => ({}));
        notify(t('入力エラー: ') + (errData.message || t('入力内容を確認してください。')), 'error');
      } else {
        notify(isEn() ? `Update failed (HTTP ${res.status}).` : `更新に失敗しました（HTTP ${res.status}）。`, 'error');
      }
      return;
    }

    const updated = await res.json();
    if (updated && updated.id) {
      currentRestaurant = updated;
      renderRestaurantInfo(updated);
    }
    closeEditModal();
    notify(t('店舗情報を更新しました。'), 'success');
  });
}

// ─── レビュー編集モーダル ─────────────────────────────────────────────────────
const editReviewModal = document.getElementById('edit-review-modal');
const cancelEditReviewBtn = document.getElementById('cancel-edit-review-btn');
const editReviewForm = document.getElementById('edit-review-form');

function openEditReviewModal(data) {
  if (!editReviewModal) return;
  document.getElementById('edit-review-id').value         = data.id;
  document.getElementById('edit-rv-date').value           = data.date;
  document.getElementById('edit-rv-order').value          = data.order;
  document.getElementById('edit-rv-impression').value     = data.impression;
  document.getElementById('edit-rv-rating').value         = data.rating || '';

  setupCharCounter('edit-rv-order', 'edit-order-count');
  setupCharCounter('edit-rv-impression', 'edit-impression-count');

  const preview = document.getElementById('edit-rv-image-preview');
  const placeholder = document.getElementById('edit-rv-upload-placeholder');
  if (data.image) {
    preview.src = `/foodlog/${data.image}`;
    preview.style.display = 'block';
    placeholder.style.display = 'none';
  } else {
    preview.style.display = 'none';
    placeholder.style.display = 'flex';
  }

  editReviewModal.classList.add('open');
  document.getElementById('edit-rv-order').focus();
}

function closeEditReviewModal() {
  if (!editReviewModal) return;
  editReviewModal.classList.remove('open');
  editReviewForm.reset();
}

if (editReviewModal) {
  if (cancelEditReviewBtn) cancelEditReviewBtn.addEventListener('click', closeEditReviewModal);
  editReviewModal.addEventListener('click', e => { if (e.target === editReviewModal) closeEditReviewModal(); });
}

if (editReviewForm) {
  editReviewForm.addEventListener('submit', async e => {
    e.preventDefault();
    const id         = document.getElementById('edit-review-id').value;
    const date       = document.getElementById('edit-rv-date').value;
    const order      = document.getElementById('edit-rv-order').value.trim();
    const impression = document.getElementById('edit-rv-impression').value.trim();
    if (!date || !order || !impression) return;

    const btn = e.target.querySelector('button[type="submit"]');
    btn.textContent = t('保存中…'); btn.disabled = true;

    const formData = new FormData(e.target);
    const res = await fetch(`/foodlog/api/reviews.php?id=${encodeURIComponent(id)}`, {
      method: 'POST',
      headers: csrfHeaders(),
      body: formData,
    });

    btn.textContent = t('変更を保存'); btn.disabled = false;

    if (!res.ok) {
      if (res.status === 401 || res.status === 403) {
        notify(t('レビューの更新権限がありません。'), 'error');
      } else if (res.status === 422) {
        const errData = await res.json().catch(() => ({}));
        notify(t('入力エラー: ') + (errData.message || t('入力内容を確認してください。')), 'error');
      } else {
        notify(isEn() ? `Failed to update review (HTTP ${res.status}).` : `レビューの更新に失敗しました（HTTP ${res.status}）。`, 'error');
      }
      return;
    }

    closeEditReviewModal();
    notify(t('レビューを更新しました。'), 'success');
    loadReviews();
  });
}

// ─── 文字数カウンター汎用 ─────────────────────────────────────────────────────
function setupCharCounter(inputId, counterId) {
  const input = document.getElementById(inputId);
  const counter = document.getElementById(counterId);
  if (!input || !counter) return;
  const max = parseInt(input.getAttribute('maxlength')) || 999;
  const update = () => {
    const len = input.value.length;
    counter.textContent = `${len} / ${max}`;
    const ratio = len / max;
    counter.className = 'char-count' +
      (ratio >= 1 ? ' at-limit' : ratio >= 0.8 ? ' near-limit' : '');
  };
  if (!input.dataset.counterBound) {
    input.addEventListener('input', update);
    input.dataset.counterBound = '1';
  }
  update();
}

// ─── 未来日を選べないようにする ──────────────────────────────────────────────
function setupDateMax(inputId) {
  const input = document.getElementById(inputId);
  if (input) input.setAttribute('max', today);
}

function setupReviewControls() {
  const sortEl = document.getElementById('review-sort');
  const ratingEl = document.getElementById('review-rating-filter');
  const photoBtn = document.getElementById('review-photo-only');
  const myBtn = document.getElementById('review-my-only');
  const kwEl = document.getElementById('review-keyword');
  const resetBtn = document.getElementById('review-filter-reset');

  if (sortEl) {
    sortEl.addEventListener('change', () => {
      reviewFilters.sort = sortEl.value;
      currentPage = 1;
      renderReviews();
    });
  }
  if (ratingEl) {
    ratingEl.addEventListener('change', () => {
      reviewFilters.rating = ratingEl.value;
      currentPage = 1;
      renderReviews();
    });
  }
  if (photoBtn) {
    photoBtn.addEventListener('click', () => {
      reviewFilters.photoOnly = !reviewFilters.photoOnly;
      photoBtn.classList.toggle('active', reviewFilters.photoOnly);
      photoBtn.setAttribute('aria-pressed', String(reviewFilters.photoOnly));
      currentPage = 1;
      renderReviews();
    });
  }
  if (myBtn) {
    myBtn.addEventListener('click', () => {
      reviewFilters.myOnly = !reviewFilters.myOnly;
      myBtn.classList.toggle('active', reviewFilters.myOnly);
      myBtn.setAttribute('aria-pressed', String(reviewFilters.myOnly));
      currentPage = 1;
      renderReviews();
    });
  }
  if (kwEl) {
    kwEl.addEventListener('input', () => {
      reviewFilters.keyword = kwEl.value;
      currentPage = 1;
      renderReviews();
    });
  }
  if (resetBtn) {
    resetBtn.addEventListener('click', resetReviewFilters);
  }
}

function openPhotoLightbox(src, caption = '') {
  const modal = document.getElementById('photo-lightbox-modal');
  const img = document.getElementById('photo-lightbox-img');
  const cap = document.getElementById('photo-lightbox-caption');
  if (!modal || !img) return;
  img.src = src;
  if (cap) {
    cap.textContent = caption;
    cap.style.display = caption ? '' : 'none';
  }
  modal.classList.add('open');
}

function closePhotoLightbox() {
  const modal = document.getElementById('photo-lightbox-modal');
  const img = document.getElementById('photo-lightbox-img');
  if (modal) modal.classList.remove('open');
  if (img) img.src = '';
}

function setupPhotoLightbox() {
  const modal = document.getElementById('photo-lightbox-modal');
  const closeBtn = document.getElementById('photo-lightbox-close');
  if (closeBtn) closeBtn.addEventListener('click', closePhotoLightbox);
  if (modal) {
    modal.addEventListener('click', (e) => {
      if (e.target === modal) closePhotoLightbox();
    });
  }
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && modal && modal.classList.contains('open')) {
      closePhotoLightbox();
    }
  });
}

// ─── 初期化 ──────────────────────────────────────────────────────────────────
function init() {
  setupUploadArea('edit-upload-area', 'edit-upload-placeholder', 'edit-image-preview', 'edit-image');
  setupUploadArea('rv-upload-area', 'rv-upload-placeholder', 'rv-image-preview', 'rv-image');
  setupUploadArea('edit-rv-upload-area', 'edit-rv-upload-placeholder', 'edit-rv-image-preview', 'edit-rv-image');

  setupDateMax('rv-date');
  setupDateMax('edit-rv-date');

  setupCharCounter('rv-order', 'order-count');
  setupCharCounter('rv-impression', 'impression-count');

  setupCharCounter('edit-name', 'edit-name-count');
  setupCharCounter('edit-category', 'edit-category-count');
  setupCharCounter('edit-desc', 'edit-desc-count');
  setupCharCounter('edit-address', 'edit-address-count');

  setupCharCounter('edit-rv-order', 'edit-order-count');
  setupCharCounter('edit-rv-impression', 'edit-impression-count');

  setupReviewControls();
  setupPhotoLightbox();
  setupShareButton();

  loadRestaurant();
  loadReviews();
}

init();
