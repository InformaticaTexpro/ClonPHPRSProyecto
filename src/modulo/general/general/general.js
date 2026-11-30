'use strict';

(function () {
  function initialsFromText(value, fallback = 'T') {
    const cleaned = String(value || '').trim().replace(/\s+/g, ' ');
    if (!cleaned) return fallback;

    const parts = cleaned.split(' ').filter(Boolean);
    const initials = parts.slice(0, 2).map(part => part.charAt(0).toUpperCase()).join('');
    return initials || fallback;
  }

  function displayNameFromUser(user) {
    return String(user?.nombre || user?.email || user?.area || 'General').trim();
  }

  function applyUserChip(user) {
    const nombre = displayNameFromUser(user);
    const chipAvatar = document.getElementById('chipAvatar');
    const chipName = document.getElementById('chipName');
    if (chipAvatar) chipAvatar.textContent = initialsFromText(nombre, 'T');
    if (chipName) chipName.textContent = nombre.split(' ')[0] || 'General';
  }

  document.addEventListener('DOMContentLoaded', async () => {
    document.title = 'Texpro - General';

    const headerDate = document.getElementById('headerDate');
    if (headerDate) {
      headerDate.textContent = new Date().toLocaleDateString('es-CL', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
      });
    }

    const data = await window.appSidebarReady;
    if (data) applyUserChip(data.user || data.usuario || data);
  });
})();
