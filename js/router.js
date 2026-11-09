// ══════════════════════════════════════════════════════
// ROUTER
// ══════════════════════════════════════════════════════
// ══════════════════════════════════════════════════════
// HISTORY — ปุ่มย้อนกลับของเบราว์เซอร์กลับไปหน้าก่อนหน้าในแอป
// state: { sec, tab? } tab คือแท็บในแผงควบคุมครู
// ══════════════════════════════════════════════════════
let _navRestoring = false;

function navPush(state) {
  if (_navRestoring) return;
  const cur = history.state;
  if (cur && JSON.stringify(cur) === JSON.stringify(state)) return;
  if (cur) history.pushState(state, '');
  else history.replaceState(state, '');
}

// หน้าที่บทบาทนี้เข้าได้คือหน้าที่ applyRoleUI ไม่ได้ซ่อนปุ่มไว้
function navAllowed(name) {
  const el = name && document.getElementById('sl-' + name);
  return !!el && el.style.display !== 'none';
}

window.addEventListener('popstate', e => {
  const s = e.state;
  if (!s) return;
  _navRestoring = true;
  try {
    if (s.tab) A.tcTab = s.tab;
    sec(s.sec);
  } finally {
    _navRestoring = false;
  }
});

function sec(name, state = { sec: name }) {
  navPush(state);
  // ซ่อนทุก section รวมถึง s-lessons และ s-content
  ['home','lessons','scores','rec','children','teach','officer','tcodes','executive','admin','settings'].forEach(s => {
    const e = document.getElementById('s-' + s);
    if (e) e.style.display = 'none';
  });

  const el = document.getElementById('s-' + name);
  if (el) el.style.display = 'block';

  // active: sidebar + bottom nav
  document.querySelectorAll('.sl, .bn-item').forEach(a => a.classList.remove('active'));
  ['sl-' + name, 'bn-' + name].forEach(id => {
    const e = document.getElementById(id);
    if (e) e.classList.add('active');
  });

  if (name === 'home')     loadHome();
  if (name === 'lessons')  loadStudentLessons();
  if (name === 'scores')   loadScores();
  if (name === 'rec')      loadRec();
  if (name === 'children') loadChildren();
  if (name === 'teach')    loadTeach();
  if (name === 'officer')  _renderOfficerPanel();
  if (name === 'tcodes')   loadTeacherCodes();
  if (name === 'executive') _renderExecutivePanel();
  if (name === 'settings') loadSettings();
  if (name === 'admin')    loadAdmin();
}

function applyRoleUI() {
  const u = A.user;
  const isTc = u.role === 'teacher';
  const isPa = u.role === 'parent';
  const isOf = u.role === 'officer';
  const isEx = u.role === 'executive';
  const isAd = u.role === 'admin';
  const isSt = u.role === 'student';

  // Sidebar
  document.getElementById('sl-lessons').style.display   = isSt ? 'flex'  : 'none';
  document.getElementById('bn-lessons').style.display   = isSt ? 'flex'  : 'none';
  document.getElementById('sl-rec').style.display       = isPa ? 'flex'  : 'none';
  document.getElementById('sl-children').style.display  = isPa ? 'flex'  : 'none';
  // เจ้าหน้าที่/แอดมินใช้แผงเดียวกับครู แต่เห็นเฉพาะแท็บเกมและบทเรียน
  const seesTeach = isTc || isOf || isAd;
  const teachLabel = isTc ? 'แผงควบคุม' : 'บทเรียนและเกม';
  document.getElementById('sl-teach').style.display     = seesTeach ? 'flex'  : 'none';
  document.getElementById('sl-teach').textContent       = teachLabel;
  document.querySelector('#s-teach .pg-title').textContent = teachLabel;
  document.querySelector('#bn-teach span').textContent  = isTc ? 'แผงควบคุม' : 'เนื้อหา';
  document.getElementById('sl-officer').style.display   = isOf || isAd ? 'flex' : 'none';
  document.getElementById('sl-tcodes').style.display    = isOf || isAd ? 'flex' : 'none';
  document.getElementById('bn-tcodes').style.display    = isOf || isAd ? 'flex' : 'none';
  document.getElementById('sl-executive').style.display = isEx || isAd ? 'flex' : 'none';
  document.getElementById('sl-scores').style.display    = (isTc || isOf) ? 'none'  : 'flex';
  // Admin nav
  ['sl-admin'].forEach(id=>{const e=document.getElementById(id);if(e)e.style.display=isAd?'flex':'none';});
  const bnAdmin=document.getElementById('bn-admin');
  if(bnAdmin) bnAdmin.style.display=isAd?'flex':'none';
  // Bottom nav
  const bnRec      = document.getElementById('bn-rec');
  const bnChildren = document.getElementById('bn-children');
  const bnTeach    = document.getElementById('bn-teach');
  const bnScores   = document.getElementById('bn-scores');
  if (bnRec)      bnRec.style.display      = isPa ? 'flex' : 'none';
  if (bnChildren) bnChildren.style.display = isPa ? 'flex' : 'none';
  if (bnTeach)    bnTeach.style.display    = isTc || isOf ? 'flex' : 'none';
  if (bnScores)   bnScores.style.display   = isTc ? 'none' : 'flex';
}
