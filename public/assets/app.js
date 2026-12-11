// Damga — küçük ilerletmeler. Uygulama JavaScript kapalıyken de çalışır.
'use strict';

document.addEventListener('click', (ev) => {
  const el = ev.target.closest('[data-confirm]');
  if (el && !window.confirm(el.dataset.confirm)) {
    ev.preventDefault();
  }
  if (ev.target.closest('[data-print]')) {
    window.print();
  }
});

// "Hariç" ya da "Karar yok" seçiliyken uygulama alanlarını gizle.
document.querySelectorAll('.entry-form').forEach((form) => {
  const sync = () => {
    const v = form.querySelector('input[name="applicable"]:checked');
    form.classList.toggle('is-not-applicable', !v || v.value !== '1');
  };
  form.addEventListener('change', sync);
  sync();
});

// Açık / koyu tema: seçim tarayıcıda saklanır; seçilmemişse sistem teması geçerli.
document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
  btn.addEventListener('click', () => {
    const d = document.documentElement;
    const dark = d.dataset.theme ? d.dataset.theme === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
    d.dataset.theme = dark ? 'light' : 'dark';
    try { localStorage.setItem('damga-theme', d.dataset.theme); } catch (e) { /* yok say */ }
  });
});

// Dar ekranda kenar çubuğu çekmece olarak açılır.
document.querySelectorAll('[data-menu]').forEach((btn) => {
  btn.addEventListener('click', () => {
    const open = document.body.classList.toggle('menu-open');
    document.querySelectorAll('.menu-btn').forEach((b) => b.setAttribute('aria-expanded', String(open)));
  });
});
document.addEventListener('keydown', (ev) => {
  if (ev.key === 'Escape') document.body.classList.remove('menu-open');
  // "/" ile aramaya odaklan (yazı alanında değilken).
  if (ev.key === '/' && !ev.target.closest('input, textarea, select, [contenteditable]')) {
    const q = document.querySelector('.top-search input');
    if (q) { ev.preventDefault(); q.focus(); }
  }
});

// Adım adım form. İşaretleme: <form data-stepper> içinde <fieldset class="step" data-title="…">.
// Son adım .step-review ise önceki adımlardaki alanların özeti oraya yazılır.
// JavaScript kapalıyken bütün adımlar alt alta görünür ve form yine gönderilir.
const fieldLabel = (el) => {
  if (el.dataset.label) return el.dataset.label;
  const lab = el.closest('label');
  if (lab) {
    const t = Array.from(lab.childNodes).filter((n) => n.nodeType === 3).map((n) => n.textContent).join(' ').trim();
    if (t) return t;
  }
  const fs = el.closest('fieldset');
  const leg = fs && fs.querySelector('legend');
  return leg ? leg.textContent.trim() : el.name;
};
const fieldValue = (el) => {
  if (el.tagName === 'SELECT') return Array.from(el.selectedOptions).map((o) => o.textContent.trim()).join(', ');
  if (el.type === 'file') return Array.from(el.files || []).map((f) => f.name + ' (' + Math.max(1, Math.round(f.size / 1024)) + ' KB)').join(', ');
  if (el.type === 'checkbox') return el.checked ? (el.dataset.on || 'Evet') : (el.dataset.off || '');
  if (el.type === 'radio') return el.checked ? fieldLabel(el) : '';
  return el.value.trim();
};

document.querySelectorAll('form[data-stepper]').forEach((form) => {
  const steps = Array.from(form.querySelectorAll('.step'));
  if (steps.length < 2) return;
  form.classList.add('is-stepper');
  let cur = 0;

  const nav = document.createElement('ol');
  nav.className = 'stepper-nav';
  nav.setAttribute('aria-label', 'Adımlar');
  steps.forEach((s, i) => {
    const li = document.createElement('li');
    const b = document.createElement('button');
    b.type = 'button';
    b.innerHTML = '<span class="num"></span><span class="lbl"></span>';
    b.querySelector('.num').textContent = String(i + 1);
    b.querySelector('.lbl').textContent = s.dataset.title || ('Adım ' + (i + 1));
    b.addEventListener('click', () => go(i));
    li.appendChild(b);
    nav.appendChild(li);
  });
  // Sunucuda devam eden adımlar (ör. "Kontrol ve onay") yalnızca gösterilir.
  (form.dataset.extraSteps || '').split('|').filter(Boolean).forEach((t, k) => {
    const li = document.createElement('li');
    li.className = 'later';
    li.innerHTML = '<span class="s"><span class="num"></span><span class="lbl"></span></span>';
    li.querySelector('.num').textContent = String(steps.length + k + 1);
    li.querySelector('.lbl').textContent = t;
    nav.appendChild(li);
  });
  form.insertBefore(nav, steps[0]);

  const bar = document.createElement('div');
  bar.className = 'stepper-actions';
  bar.innerHTML = '<button type="button" class="btn btn-ghost" data-prev>← Geri</button><span class="stepper-count muted small"></span><button type="button" class="btn btn-primary" data-next>İleri →</button>';
  const submit = form.querySelector('[data-step-submit]');
  if (submit) {
    const wrap = submit.closest('.btn-row, .actions') || submit;
    bar.appendChild(submit);
    if (wrap !== submit) {
      // "Vazgeç" gibi bağlantılar adım düğmeleriyle aynı satırda dursun.
      wrap.querySelectorAll('a').forEach((a) => bar.insertBefore(a, bar.querySelector('.stepper-count')));
      if (!wrap.querySelector('button, a')) wrap.remove();
      else wrap.classList.add('stepper-extra');
    }
  }
  steps[steps.length - 1].after(bar);
  const prev = bar.querySelector('[data-prev]');
  const next = bar.querySelector('[data-next]');

  const valid = (i) => {
    const bad = Array.from(steps[i].querySelectorAll('input, select, textarea')).find((el) => !el.disabled && !el.checkValidity());
    if (bad) {
      bad.reportValidity();
      return false;
    }
    const need = steps[i].dataset.needChecked;
    if (need && !steps[i].querySelector(need + ':checked')) {
      window.alert(steps[i].dataset.needMessage || 'En az birini seçin.');
      return false;
    }
    return true;
  };

  const review = () => {
    const box = form.querySelector('.step-review [data-review]');
    if (!box) return;
    box.innerHTML = '';
    steps.slice(0, -1).forEach((s) => {
      const h = document.createElement('dt');
      h.className = 'review-step';
      h.textContent = s.dataset.title || '';
      box.appendChild(h);
      box.appendChild(document.createElement('dd'));
      const seen = new Set();
      s.querySelectorAll('input, select, textarea').forEach((el) => {
        if (!el.name || el.type === 'hidden' || el.disabled || el.dataset.review === 'skip') return;
        if (el.dataset.review === 'nonempty' && !el.value.trim()) return;
        if (el.type === 'checkbox' && el.name.endsWith('[]')) {
          if (seen.has(el.name)) return;
          seen.add(el.name);
          const n = s.querySelectorAll('input[name="' + el.name + '"]:checked').length;
          const dt = document.createElement('dt');
          dt.textContent = el.dataset.groupLabel || 'Seçilen';
          const dd = document.createElement('dd');
          dd.textContent = n + ' kayıt';
          box.append(dt, dd);
          return;
        }
        const v = fieldValue(el);
        if (el.type === 'radio' && !el.checked) return;
        const dt = document.createElement('dt');
        dt.textContent = el.type === 'radio' ? (el.dataset.groupLabel || 'Seçim') : fieldLabel(el);
        const dd = document.createElement('dd');
        dd.textContent = v || '—';
        if (!v) dd.className = 'muted';
        box.append(dt, dd);
      });
    });
  };

  const go = (i) => {
    if (i > cur) {
      for (let k = cur; k < i; k++) {
        if (!valid(k)) { show(k); return; }
      }
    }
    show(i);
  };
  const show = (i) => {
    cur = Math.max(0, Math.min(steps.length - 1, i));
    steps.forEach((s, k) => { s.hidden = k !== cur; });
    Array.from(nav.children).filter((li) => !li.classList.contains('later')).forEach((li, k) => {
      li.className = k < cur ? 'done' : (k === cur ? 'current' : '');
      li.querySelector('button').setAttribute('aria-current', k === cur ? 'step' : 'false');
    });
    prev.hidden = cur === 0;
    next.hidden = cur === steps.length - 1;
    if (submit) submit.hidden = cur !== steps.length - 1;
    bar.querySelector('.stepper-count').textContent = (cur + 1) + ' / ' + nav.children.length;
    if (steps[cur].classList.contains('step-review')) review();
    form.dispatchEvent(new CustomEvent('stepchange', { detail: cur }));
  };
  prev.addEventListener('click', () => show(cur - 1));
  next.addEventListener('click', () => { if (valid(cur)) { show(cur + 1); const f = steps[cur].querySelector('input:not([type=hidden]), select, textarea'); if (f) f.focus(); } });
  form.addEventListener('submit', (ev) => {
    if (cur < steps.length - 1) {
      ev.preventDefault();
      next.click();
    }
  });
  // Sunucu bir adımda hata döndürdüyse o adımla başla.
  const start = steps.findIndex((s) => s.dataset.start === '1');
  show(start > 0 ? start : 0);
});

// Seçili kayıt sayısı: <b data-count-of="ad[]">.
document.querySelectorAll('[data-count-of]').forEach((out) => {
  const name = out.dataset.countOf;
  const upd = () => { out.textContent = String(document.querySelectorAll('input[name="' + name + '"]:checked').length); };
  document.addEventListener('change', upd);
  upd();
});

// Seçime göre göster / gizle: data-show-when="alan=değer" ya da "alan!=değer".
// Gizlenen bloktaki alanlar devre dışı kalır, gönderilmez.
document.querySelectorAll('[data-show-when]').forEach((el) => {
  const m = el.dataset.showWhen.match(/^([^!=]+)(!?=)(.*)$/);
  if (!m) return;
  const [, name, op, val] = m;
  const form = el.closest('form');
  const sync = () => {
    const fields = Array.from(form.querySelectorAll('[name="' + name + '"]'));
    const f = fields.find((x) => (x.type === 'radio' || x.type === 'checkbox') ? x.checked : true);
    const cur = f && !f.disabled ? (f.type === 'checkbox' && !f.checked ? '' : f.value.trim().toUpperCase()) : '';
    const on = op === '=' ? cur === val.toUpperCase() : cur !== '' && cur !== val.toUpperCase();
    el.hidden = !on;
    el.querySelectorAll('input, select, textarea').forEach((i) => { i.disabled = !on; });
  };
  form.addEventListener('change', sync);
  form.addEventListener('input', sync);
  sync();
});

// Süzgeç formları: seçim değişince gönder.
document.querySelectorAll('form[data-autosubmit]').forEach((f) => {
  f.addEventListener('change', () => f.submit());
});
