/**
 * Nepal Education Portal — Main JavaScript
 * Handles: Navigation, SEE Result Fetch, College Filter, Tabs, Animations
 */

'use strict';

// ═══════════════════════════════════════════════════════════
// NAVIGATION
// ═══════════════════════════════════════════════════════════

const hamburger  = document.getElementById('hamburger');
const mobileNav  = document.getElementById('mobileNav');
const navLinks   = document.querySelectorAll('.nav-links a, .mobile-nav a');

// Highlight active nav link
(function setActiveNav() {
  const page = location.pathname.split('/').pop() || 'index.html';
  navLinks.forEach(a => {
    const href = a.getAttribute('href');
    if (href === page || (page === '' && href === 'index.html')) {
      a.classList.add('active');
    }
  });
})();

// Hamburger toggle
if (hamburger && mobileNav) {
  hamburger.addEventListener('click', () => {
    hamburger.classList.toggle('open');
    mobileNav.classList.toggle('open');
    document.body.style.overflow = mobileNav.classList.contains('open') ? 'hidden' : '';
  });

  // Close on outside click
  document.addEventListener('click', e => {
    if (!hamburger.contains(e.target) && !mobileNav.contains(e.target)) {
      hamburger.classList.remove('open');
      mobileNav.classList.remove('open');
      document.body.style.overflow = '';
    }
  });

  // Close on mobile nav link click
  mobileNav.querySelectorAll('a').forEach(a =>
    a.addEventListener('click', () => {
      hamburger.classList.remove('open');
      mobileNav.classList.remove('open');
      document.body.style.overflow = '';
    })
  );
}

// ═══════════════════════════════════════════════════════════
// BACK TO TOP
// ═══════════════════════════════════════════════════════════

const backToTopBtn = document.getElementById('backToTop');
if (backToTopBtn) {
  window.addEventListener('scroll', () => {
    backToTopBtn.classList.toggle('visible', window.scrollY > 300);
  });
  backToTopBtn.addEventListener('click', () => window.scrollTo({ top: 0, behavior: 'smooth' }));
}

// ═══════════════════════════════════════════════════════════
// INTERSECTION OBSERVER — Fade-in Animations
// ═══════════════════════════════════════════════════════════

const observerOpts = { threshold: 0.12, rootMargin: '0px 0px -40px 0px' };
const fadeObserver = new IntersectionObserver((entries) => {
  entries.forEach(e => {
    if (e.isIntersecting) {
      e.target.classList.add('in-view');
      fadeObserver.unobserve(e.target);
    }
  });
}, observerOpts);

// Add fade class to cards, sections
document.querySelectorAll('.card, .quick-link-card, .stream-card, .notice-item, .scholarship-card, .college-card')
  .forEach(el => {
    el.style.opacity = '0';
    el.style.transform = 'translateY(20px)';
    el.style.transition = 'opacity 0.5s ease, transform 0.5s ease';
    fadeObserver.observe(el);
  });

document.addEventListener('animationend', () => {}, { once: true });

// Inject in-view styles once
const styleSheet = document.createElement('style');
styleSheet.textContent = `.in-view { opacity: 1 !important; transform: translateY(0) !important; }`;
document.head.appendChild(styleSheet);

// ═══════════════════════════════════════════════════════════
// SEE RESULT CHECKER
// ═══════════════════════════════════════════════════════════

const seeForm        = document.getElementById('seeResultForm');
const symbolInput    = document.getElementById('symbolNumber');
const loadingOverlay = document.getElementById('loadingOverlay');
const resultCard     = document.getElementById('resultCard');
const errorBox       = document.getElementById('errorBox');

if (seeForm) {
  seeForm.addEventListener('submit', async (e) => {
    e.preventDefault();

    const symbol   = symbolInput ? symbolInput.value.trim() : '';
    const district = document.getElementById('districtSelect')?.value?.trim() || '';
    const fullname = document.getElementById('fullName')?.value?.trim() || 'Student';
    const mobile   = document.getElementById('mobileNumber')?.value?.trim() || '9800000000';

    // ── Client-side validation ──────────────────────────────
    if (!symbol) {
      showError('Please enter your symbol number.');
      return;
    }
    if (!/^\d{7,10}$/.test(symbol)) {
      showError('Invalid symbol number. Please enter 7–10 digits (no spaces or letters).');
      return;
    }
    if (!district) {
      showError('Please select your district.');
      // Highlight the select
      document.getElementById('districtSelect')?.focus();
      return;
    }

    resetResultUI();
    showLoading(true);

    // Disable submit button while loading
    const searchBtn = document.getElementById('searchBtn');
    if (searchBtn) { searchBtn.disabled = true; searchBtn.innerHTML = '⏳ Fetching…'; }

    try {
      const response = await fetch('api/see-result.php', {
        method:  'POST',
        headers: { 'Content-Type': 'application/json' },
        body:    JSON.stringify({
          symbol_number: symbol,
          district:      district,
          fullname:      fullname || 'Student',
          mobile:        mobile   || '9800000000',
        }),
      });

      const json = await response.json();

      if (json.success && json.data) {
        renderResult(json.data);
      } else {
        // In dev mode the server returns a _debug_body field — show it in console + error box
        let msg = json.message || 'No result found. Please verify your symbol number and district.';
        if (json.data && json.data._debug_body) {
          console.group('🐛 SEE API Debug Response');
          console.log('HTTP Code:', json.data._debug_http_code);
          console.log('Raw body from Ekantipur:\n', json.data._debug_body);
          console.groupEnd();
          msg += '\n\n[Dev] Server got HTTP ' + json.data._debug_http_code + ' from Ekantipur. Check browser console for raw response.';
        }
        if (json.data && json.data._debug) {
          console.error('🐛 cURL error:', json.data._debug);
        }
        showError(msg);
      }
    } catch (err) {
      console.error('Fetch error:', err);
      showError('Network error. Please check your internet connection and try again.');
    } finally {
      showLoading(false);
      if (searchBtn) { searchBtn.disabled = false; searchBtn.innerHTML = '🔍 Check Result'; }
    }
  });
}

// ── Helpers ──────────────────────────────────────────────

function showLoading(state) {
  if (!loadingOverlay) return;
  loadingOverlay.classList.toggle('active', state);
}

function resetResultUI() {
  if (resultCard) resultCard.classList.remove('active');
  if (errorBox)   errorBox.classList.remove('active');
}

function showError(message) {
  if (!errorBox) return;
  errorBox.querySelector('.error-msg').textContent = message;
  errorBox.classList.add('active');
  errorBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

function renderResult(data) {
  if (!resultCard) return;

  // Header
  const name = data.name || 'N/A';
  resultCard.querySelector('#resName').textContent   = name;
  resultCard.querySelector('#resSymbol').textContent = `Symbol No: ${data.symbol_number}`;
  resultCard.querySelector('#resAvatar').textContent = name.charAt(0).toUpperCase();

  // Status badge
  const statusEl = resultCard.querySelector('#resStatus');
  const passed   = (data.status || '').toUpperCase() === 'PASSED';
  statusEl.textContent  = passed ? '✓ PASSED' : '✗ NOT PASSED';
  statusEl.className    = `result-status-badge ${passed ? 'status-passed' : 'status-failed'}`;

  // GPA
  const gpa = parseFloat(data.gpa) || 0;
  resultCard.querySelector('#resGPA').textContent      = gpa.toFixed(2);
  resultCard.querySelector('#resDivision').textContent = data.division || getDivision(gpa);

  // Info grid
  resultCard.querySelector('#resSchool').textContent   = data.school   || '—';
  resultCard.querySelector('#resDistrict').textContent = data.district || '—';
  resultCard.querySelector('#resDOB').textContent      = data.dob      || '—';
  resultCard.querySelector('#resExamYear').textContent = data.year     || '—';
  resultCard.querySelector('#resBoard').textContent    = data.board    || 'National Examination Board (NEB), Nepal';
  resultCard.querySelector('#resExamType').textContent = data.exam_type|| 'SEE (Secondary Education Examination)';

  // Subject table
  const tbody = resultCard.querySelector('#subjectsTableBody');
  tbody.innerHTML = '';
  if (Array.isArray(data.subjects) && data.subjects.length > 0) {
    data.subjects.forEach((sub, idx) => {
      const tr       = document.createElement('tr');
      const gradeKey = (sub.grade || 'D').replace('+', '-plus');
      tr.innerHTML = `
        <td>${idx + 1}</td>
        <td>${sub.code || '—'}</td>
        <td>${sub.name || '—'}</td>
        <td>${sub.credit ?? '—'}</td>
        <td><span class="grade-chip grade-${gradeKey}">${sub.grade || '—'}</span></td>
        <td>${sub.gpa != null ? parseFloat(sub.gpa).toFixed(1) : '—'}</td>
      `;
      tbody.appendChild(tr);
    });
  } else {
    tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:#999;">No subject data available.</td></tr>';
  }

  resultCard.classList.add('active');
  resultCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function getDivision(gpa) {
  if (gpa >= 3.6) return 'Distinction';
  if (gpa >= 3.2) return 'First Division';
  if (gpa >= 2.8) return 'Second Division';
  if (gpa >= 2.0) return 'Third Division';
  return 'Not Passed';
}

// ═══════════════════════════════════════════════════════════
// SEE INFO TABS
// ═══════════════════════════════════════════════════════════

const tabBtns     = document.querySelectorAll('.info-tab');
const tabContents = document.querySelectorAll('.info-tab-content');

tabBtns.forEach(btn => {
  btn.addEventListener('click', () => {
    const target = btn.dataset.tab;
    tabBtns.forEach(b     => b.classList.remove('active'));
    tabContents.forEach(c => c.classList.remove('active'));
    btn.classList.add('active');
    const content = document.getElementById(target);
    if (content) content.classList.add('active');
  });
});

// ═══════════════════════════════════════════════════════════
// COLLEGE SEARCH & FILTER (+2 page)
// ═══════════════════════════════════════════════════════════

const collegeSearchInput  = document.getElementById('collegeSearch');
const collegeStreamFilter = document.getElementById('collegeStreamFilter');
const collegeDistFilter   = document.getElementById('collegeDistFilter');
const collegeCards        = document.querySelectorAll('.college-card');
const noCollegeMsg        = document.getElementById('noCollegeMsg');

function filterColleges() {
  const searchVal  = (collegeSearchInput?.value  || '').toLowerCase().trim();
  const streamVal  = (collegeStreamFilter?.value || '').toLowerCase();
  const distVal    = (collegeDistFilter?.value   || '').toLowerCase();
  let   visible    = 0;

  collegeCards.forEach(card => {
    const name    = card.dataset.name    || '';
    const streams = card.dataset.streams || '';
    const dist    = card.dataset.dist    || '';

    const matchSearch = !searchVal || name.includes(searchVal);
    const matchStream = !streamVal || streams.includes(streamVal);
    const matchDist   = !distVal   || dist.includes(distVal);

    if (matchSearch && matchStream && matchDist) {
      card.classList.remove('college-hidden');
      visible++;
    } else {
      card.classList.add('college-hidden');
    }
  });

  if (noCollegeMsg) {
    noCollegeMsg.style.display = visible === 0 ? 'block' : 'none';
  }
}

if (collegeSearchInput)  collegeSearchInput.addEventListener('input',  filterColleges);
if (collegeStreamFilter) collegeStreamFilter.addEventListener('change', filterColleges);
if (collegeDistFilter)   collegeDistFilter.addEventListener('change',  filterColleges);

// ═══════════════════════════════════════════════════════════
// TICKER PAUSE ON HOVER
// ═══════════════════════════════════════════════════════════

const tickerText = document.querySelector('.ticker-text');
if (tickerText) {
  tickerText.addEventListener('mouseenter', () => tickerText.style.animationPlayState = 'paused');
  tickerText.addEventListener('mouseleave', () => tickerText.style.animationPlayState = 'running');
}

// ═══════════════════════════════════════════════════════════
// NOTICE BOARD — LIVE DATE
// ═══════════════════════════════════════════════════════════

const liveDateEl = document.getElementById('liveDate');
if (liveDateEl) {
  const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
  const now    = new Date();
  liveDateEl.textContent = `${now.getDate()} ${months[now.getMonth()]} ${now.getFullYear()}`;
}

// ═══════════════════════════════════════════════════════════
// DUMMY ADMIT CARD DOWNLOAD
// ═══════════════════════════════════════════════════════════

const admitDownloadBtns = document.querySelectorAll('.admit-download-btn');
admitDownloadBtns.forEach(btn => {
  btn.addEventListener('click', (e) => {
    e.preventDefault();
    const original = btn.innerHTML;
    btn.innerHTML  = '⏳ Preparing...';
    btn.disabled   = true;
    setTimeout(() => {
      btn.innerHTML = '✓ Ready (Demo)';
      setTimeout(() => {
        btn.innerHTML = original;
        btn.disabled  = false;
      }, 2000);
    }, 1500);
  });
});

// ═══════════════════════════════════════════════════════════
// SMOOTH ANCHOR SCROLLING
// ═══════════════════════════════════════════════════════════

document.querySelectorAll('a[href^="#"]').forEach(anchor => {
  anchor.addEventListener('click', (e) => {
    const target = document.querySelector(anchor.getAttribute('href'));
    if (target) {
      e.preventDefault();
      target.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  });
});
