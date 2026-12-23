</main>
<style>
.cs-footer {
  text-align: center;
  margin-top: 34px;
  padding: 28px 16px 38px;
  font-size: 12.5px;
  color: var(--muted, #64748b);
  line-height: 1.6;
}
.cs-footer-inner {
  max-width: 1040px;
  margin: 0 auto;
  padding: 16px 20px;
  border-top: 1px solid rgba(124, 92, 255, 0.16);
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  align-items: center;
  gap: 10px 14px;
}
.cs-footer-label {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-weight: 600;
  color: var(--ink, #2d2540);
}
.cs-footer-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 12px;
  border-radius: 999px;
  background: rgba(124, 92, 255, 0.08);
  border: 1px solid rgba(124, 92, 255, 0.18);
  transition: transform 0.15s ease, background 0.15s ease;
}
.cs-footer-chip:hover {
  transform: translateY(-1px);
  background: rgba(124, 92, 255, 0.14);
}
.cs-footer a {
  color: var(--primary, #7c5cff);
  font-weight: 600;
  text-decoration: none;
}
.cs-footer a:hover {
  text-decoration: underline;
}
html.tema-gelap .cs-footer-inner {
  border-top-color: rgba(255, 255, 255, 0.1);
}
html.tema-gelap .cs-footer-label {
  color: #e9e7f5;
}
html.tema-gelap .cs-footer-chip {
  background: rgba(255, 255, 255, 0.06);
  border-color: rgba(255, 255, 255, 0.12);
}
html.tema-gelap .cs-footer-chip:hover {
  background: rgba(255, 255, 255, 0.11);
}
html.tema-gelap .cs-footer a {
  color: #b7c9ff;
}
</style>
<footer class="cs-footer">
  <div class="cs-footer-inner">
    <span class="cs-footer-label">💬 Customer Service Perpustakaan Akamsi</span>
    <span class="cs-footer-chip">
      <span>📱</span>
      <a href="https://wa.me/6287728368550" target="_blank" rel="noopener">0877-2836-8550</a>
    </span>
    <span class="cs-footer-chip">
      <span>✉️</span>
      <a href="mailto:perpusakamsi@gmail.com">perpusakamsi@gmail.com</a>
    </span>
  </div>
</footer>
<script>
function sinkronLabelTema() {
  var gelap = document.documentElement.classList.contains('tema-gelap');
  var ikon = document.getElementById('ikonTema');
  var teks = document.getElementById('teksTema');
  if (ikon) ikon.textContent = gelap ? '☀️' : '🌙';
  if (teks) teks.textContent = gelap ? 'Terang' : 'Gelap';
}

function toggleTema() {
  var html = document.documentElement;
  var jadiGelap = !html.classList.contains('tema-gelap');
  if (jadiGelap) {
    html.classList.add('tema-gelap');
    try { localStorage.setItem('tema_perpus', 'gelap'); } catch (e) {}
  } else {
    html.classList.remove('tema-gelap');
    try { localStorage.setItem('tema_perpus', 'terang'); } catch (e) {}
  }
  sinkronLabelTema();
}

function togglePanelSetting(e) {
  if (e) e.stopPropagation();
  var panel = document.getElementById('panelSettingNav');
  if (!panel) return;
  panel.classList.toggle('buka');
}

document.addEventListener('click', function(e) {
  var panel = document.getElementById('panelSettingNav');
  var btn = document.getElementById('btnSettingNav');
  if (!panel || !panel.classList.contains('buka')) return;
  if (panel.contains(e.target) || (btn && btn.contains(e.target))) return;
  panel.classList.remove('buka');
});

sinkronLabelTema();
</script>
</body></html>
