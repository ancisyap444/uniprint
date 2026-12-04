/* Sign in: POST /api/auth/login (email + password) or POST /api/auth/google (Google ID token). */
(function () {
  const form = document.getElementById('loginForm');
  const params = UI.params();
  const next = params.get('next');

  if (params.get('expired')) {
    const banner = form.querySelector('.form-error');
    banner.textContent = 'Your session ended. Please sign in again.';
    banner.hidden = false;
  }
  if (next) document.getElementById('registerLink').href = '/register.html?next=' + encodeURIComponent(next);

  // Already signed in? Go straight in.
  if (API.token() && API.user() && !params.get('expired')) {
    location.href = next || UI.homeFor(API.user().role);
    return;
  }

  /** After any successful sign-in: store the token + user, then go to the right page. */
  function finish(session) {
    API.setSession(session.token, session.user);
    const target = next && session.user.role === 'student' ? next : UI.homeFor(session.user.role);
    location.href = target;
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    UI.clearErrors(form);
    const body = UI.formData(form);
    await UI.busy(document.getElementById('loginBtn'), async () => {
      try {
        finish(await API.post('/api/auth/login', body));
      } catch (err) {
        UI.showError(err, form);
      }
    });
  });

  // Demo account shortcuts (fills the form)
  form.querySelectorAll('[data-email]').forEach((b) => b.addEventListener('click', () => {
    form.email.value = b.dataset.email;
    form.password.value = 'UniPrint@2026';
    form.password.focus();
  }));

  // ---- External API: Google Identity Services ----
  UI.config().then((cfg) => {
    if (!cfg.google_client_id) return;
    const script = document.createElement('script');
    script.src = 'https://accounts.google.com/gsi/client';
    script.async = true;
    script.onload = () => {
      google.accounts.id.initialize({
        client_id: cfg.google_client_id,
        // Google calls this with an ID token; we send it to OUR API, which verifies it with Google.
        callback: async (response) => {
          try {
            finish(await API.post('/api/auth/google', { credential: response.credential }));
          } catch (err) {
            UI.showError(err, form);
          }
        },
      });
      google.accounts.id.renderButton(document.getElementById('googleBtn'), { theme: 'outline', size: 'large', width: 320, text: 'continue_with' });
      document.getElementById('googleBox').hidden = false;
    };
    document.head.append(script);
  }).catch(() => {});
})();
