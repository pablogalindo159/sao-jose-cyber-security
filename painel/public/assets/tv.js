// Roda também em navegador de TV antigo: sem recursos novos da linguagem.
(function () {
  var b = document.body, palco = document.getElementById('palco'), telas = document.getElementById('telas'), queda = document.getElementById('queda');
  var TROCA = 20, LER = 10, tela = 0, falta = TROCA, vez = 0, ultima = Date.now(), vistos = JSON.parse(b.getAttribute('data-criticos')), som = null, fim = false;
  // Relógio do servidor: o da TV costuma estar errado.
  var dif = +b.getAttribute('data-agora') - Date.now(), fuso = b.getAttribute('data-fuso');
  function cabe() {
    var e = Math.min(innerWidth / 1920, innerHeight / 1080);
    palco.style.transform = 'translate(' + (innerWidth - 1920 * e) / 2 + 'px,' + (innerHeight - 1080 * e) / 2 + 'px) scale(' + e + ')';
  }
  function hora(d, seg) { var o = { hour: '2-digit', minute: '2-digit', timeZone: fuso }; if (seg) o.second = '2-digit'; return d.toLocaleTimeString('pt-BR', o); }
  function relogio() {
    var d = new Date(Date.now() + dif), h = hora(d), s = d.toLocaleDateString('pt-BR', { weekday: 'short', day: 'numeric', month: 'long', timeZone: fuso });
    [].forEach.call(document.querySelectorAll('[data-hora]'), function (x) { x.textContent = h; });
    [].forEach.call(document.querySelectorAll('[data-dia]'), function (x) { x.textContent = s; });
  }
  function mostra() {
    [].forEach.call(document.querySelectorAll('.tela'), function (x, i) { x.className = 'tela' + (i === tela ? ' on' : ''); });
    [].forEach.call(document.querySelectorAll('footer i'), function (x, i) { x.className = i === tela ? 'on' : ''; });
  }
  function toca() {
    if (!som) return;
    [0, .35, .7].forEach(function (t, i) {
      var o = som.createOscillator(), g = som.createGain(), a = som.currentTime + t;
      o.frequency.value = i === 1 ? 660 : 880; o.connect(g); g.connect(som.destination);
      g.gain.setValueAtTime(.0001, a); g.gain.exponentialRampToValueAtTime(.4, a + .03); g.gain.exponentialRampToValueAtTime(.0001, a + .3); o.start(a); o.stop(a + .32);
    });
  }
  function pisca() { palco.className = 'pisca'; clearTimeout(pisca.t); pisca.t = setTimeout(function () { palco.className = ''; }, 30000); }
  function parou(t, inteira) { queda.textContent = t; queda.className = inteira ? '' : 'faixa'; queda.hidden = false; }
  function ler() {
    if (fim) return;
    var x = new XMLHttpRequest(); x.open('GET', b.getAttribute('data-url') + '?vez=' + vez); x.timeout = 9000; x.setRequestHeader('Accept', 'application/json');
    x.onload = function () {
      if (x.status === 404) { fim = true; telas.innerHTML = ''; return parou('Este link foi cancelado. Peça um novo para ver o painel.', true); }
      if (x.status === 401 || x.status === 403) { return location.reload(); }
      var r; try { r = x.status === 200 ? JSON.parse(x.responseText) : null; } catch (e) { r = null; }
      if (!r || typeof r.html !== 'string') return;
      if (r.versao !== b.getAttribute('data-versao')) return location.reload();
      telas.innerHTML = r.html; mostra(); relogio(); ultima = Date.now(); queda.hidden = true;
      document.getElementById('atual').textContent = 'Atualizado às ' + hora(new Date(Date.now() + dif), true);
      if (r.criticos.some(function (i) { return vistos.indexOf(i) < 0; })) { tela = 0; falta = TROCA; mostra(); pisca(); toca(); }
      vistos = r.criticos;
    };
    x.send();
  }
  var bs = document.getElementById('som'), bt = document.getElementById('cheia'), AC = window.AudioContext || window.webkitAudioContext;
  if (!AC) bs.hidden = true;
  // O navegador só deixa tocar depois de um clique.
  bs.onclick = function () { if (som) { som.close(); som = null; bs.textContent = 'Ligar o som do alerta'; } else { som = new AC(); toca(); bs.textContent = 'Som ligado'; } };
  if (!document.documentElement.requestFullscreen) bt.hidden = true;
  bt.onclick = function () { if (document.fullscreenElement) document.exitFullscreen(); else document.documentElement.requestFullscreen(); };
  addEventListener('resize', cabe); cabe(); mostra(); relogio();
  setInterval(function () {
    if (fim) return;
    relogio(); falta--;
    if (falta <= 0) { tela = tela ? 0 : 1; if (!tela) { vez++; } falta = TROCA; mostra(); }
    document.getElementById('prox').textContent = 'Próxima tela em ' + falta + ' s';
    // Dado velho não pode parecer atual.
    var s = (Date.now() - ultima) / 1000; if (s > 40) parou('Sem contato com o painel desde ' + hora(new Date(ultima + dif)) + '. Os números estão parados.');
  }, 1000);
  setInterval(ler, LER * 1000);
  // Em TV que fica semanas ligada, recomeça a página de madrugada.
  setInterval(function () { var d = new Date(Date.now() + dif); if (d.getHours() === 4 && d.getMinutes() < 5 && Date.now() - ultima < 40000 && !som) location.reload(); }, 300000);
})();
