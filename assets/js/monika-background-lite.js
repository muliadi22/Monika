/* MONIKA: kontur & jaringan ringan (visual saja, tanpa request/database) */
(function () {
  'use strict';
  const contour = document.getElementById('contour');
  if (contour) {
    const segments = [];
    for (let i = 0; i < 18; i++) {
      const y0 = 40 + i * 58;
      let d = '';
      for (let x = 0; x <= 1620; x += 30) {
        const y = y0 + 26 * Math.sin(x / 260 + i * .35) + 18 * Math.sin(x / 130 - i * .5) + 12 * Math.cos(x / 410 + i * .2);
        d += (x ? ' L' : 'M') + x + ',' + Math.round(y);
      }
      segments.push('<path d="' + d + '"/>');
    }
    contour.innerHTML = '<svg viewBox="0 0 1600 1000" preserveAspectRatio="xMidYMid slice"><g class="c-a">' + segments.slice(0, 9).join('') + '</g><g class="c-b">' + segments.slice(9).join('') + '</g></svg>';
  }

  const cv = document.getElementById('netCanvas');
  if (!cv || !cv.getContext) return;
  const ctx = cv.getContext('2d', {alpha:true});
  if (!ctx) return;
  const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const small = window.matchMedia('(max-width: 767.98px)');
  const root = document.documentElement;
  let W = 0, H = 0, particles = [], mx = -1000, my = -1000;
  let timer = null, resizeTimer = null;
  function allowed() { return !document.hidden && !motion.matches && !small.matches; }
  function size() {
    W = window.innerWidth;
    H = window.innerHeight;
    // Latar beresolusi ringan: canvas diperkecil tanpa mengubah ukuran CSS.
    const scale = .72;
    cv.width = Math.max(1, Math.floor(W * scale));
    cv.height = Math.max(1, Math.floor(H * scale));
    ctx.setTransform(scale, 0, 0, scale, 0, 0);
    const n = Math.min(12, Math.max(7, Math.floor(W * H / 110000)));
    particles = Array.from({length:n}, () => ({
      x:Math.random() * W, y:Math.random() * H,
      vx:(Math.random() - .5) * .30, vy:(Math.random() - .5) * .30,
      r:Math.random() * 1.2 + .8
    }));
  }
  function draw() {
    if (!allowed()) return;
    const dark = root.getAttribute('data-theme') === 'dark';
    const dot = dark ? '165,180,252' : '79,70,229';
    const line = dark ? '125,211,252' : '99,102,241';
    ctx.clearRect(0, 0, W, H);
    particles.forEach((p, i) => {
      p.x += p.vx; p.y += p.vy;
      if (p.x < 0 || p.x > W) p.vx *= -1;
      if (p.y < 0 || p.y > H) p.vy *= -1;
      const dx = mx - p.x, dy = my - p.y, dist = Math.hypot(dx,dy);
      if (dist < 130 && dist > 1) {p.x -= dx / dist * .3; p.y -= dy / dist * .3;}
      ctx.beginPath(); ctx.arc(p.x,p.y,p.r,0,Math.PI*2);
      ctx.fillStyle = 'rgba(' + dot + ',' + (dark ? .5 : .34) + ')'; ctx.fill();
      for (let j=i+1; j<particles.length; j++) {
        const q = particles[j];
        const dd = Math.hypot(p.x - q.x, p.y - q.y);
        if (dd >= 140) continue;
        ctx.beginPath(); ctx.moveTo(p.x,p.y); ctx.lineTo(q.x,q.y);
        ctx.strokeStyle = 'rgba(' + line + ',' + ((dark ? .20 : .14) * (1 - dd / 140)) + ')';
        ctx.lineWidth = 1; ctx.stroke();
      }
    });
  }
  function stop() { if (timer !== null) {clearInterval(timer); timer=null;} }
  function update() {
    stop();
    if (!allowed()) {ctx.clearRect(0,0,W,H); return;}
    size(); draw();
    timer = window.setInterval(draw, 100); // 10 FPS; sebelumnya 24 FPS.
  }
  document.addEventListener('visibilitychange',update);
  window.addEventListener('pagehide',stop);
  window.addEventListener('pageshow',update);
  window.addEventListener('resize', () => {clearTimeout(resizeTimer); resizeTimer=setTimeout(update,200);}, {passive:true});
  window.addEventListener('pointermove',e => {mx=e.clientX;my=e.clientY;}, {passive:true});
  if (motion.addEventListener) motion.addEventListener('change',update);
  if (small.addEventListener) small.addEventListener('change',update);
  update();
})();
