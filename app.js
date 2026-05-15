const SmartBank = {
  formatNPR(amount) {
    const n = Number(amount) || 0;
    return n.toLocaleString('en-IN', { maximumFractionDigits: 2, minimumFractionDigits: 0 });
  },

  formatAccountNo(accountNo) {
    const digits = String(accountNo || '').replace(/\D/g, '');
    if (digits.length <= 4) return digits;
    return digits.replace(/(\d{4})(?=\d)/g, '$1 ').trim();
  },

  initials(name) {
    return String(name || 'U')
      .split(' ')
      .filter(Boolean)
      .slice(0, 2)
      .map((p) => p[0])
      .join('')
      .toUpperCase();
  },

  async fetchDashboard() {
    const res = await fetch('api.php?action=dashboard', { credentials: 'same-origin' });
    const data = await res.json();
    if (!data.ok) {
      if (res.status === 401) window.location.href = 'login.html';
      throw new Error(data.message || 'Failed to load account');
    }
    return data;
  },

  applySidebar(user) {
    const nameEl = document.querySelector('.sidebar .user-name');
    const accEl = document.querySelector('.sidebar .user-acc');
    const avatarEl = document.querySelector('.sidebar .avatar, .sidebar .avatar-lg');
    if (nameEl) nameEl.textContent = user.name;
    if (accEl) accEl.textContent = user.account_no;
    if (avatarEl) avatarEl.textContent = this.initials(user.name);
  },

  animateBalance(el, target) {
    const raw = Math.round(Number(target) || 0);
    const start = performance.now();
    const tick = (time) => {
      const progress = Math.min((time - start) / 900, 1);
      const ease = 1 - Math.pow(1 - progress, 3);
      el.textContent = Math.round(ease * raw).toLocaleString('en-IN');
      if (progress < 1) requestAnimationFrame(tick);
    };
    requestAnimationFrame(tick);
  },
};
