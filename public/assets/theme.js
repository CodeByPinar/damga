// Damga — tema tercihi sayfa çizilmeden uygulanır (yanıp sönmeyi önler). Satır içi betik CSP'ye takılacağı için ayrı dosya.
(function () {
  var d = document.documentElement;
  d.classList.add('js');
  try {
    var t = localStorage.getItem('damga-theme');
    if (t === 'light' || t === 'dark') {
      d.dataset.theme = t;
    }
  } catch (e) { /* depolama kapalı: sistem teması */ }
})();
