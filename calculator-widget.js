(() => {
  const root = document.createElement('div');
  root.innerHTML = `
    <button class="estimate-widget-trigger" type="button" aria-haspopup="dialog" aria-controls="estimate-widget-dialog">Estimate cost <span aria-hidden="true">↗</span></button>
    <div class="estimate-widget-backdrop" id="estimate-widget-dialog" role="dialog" aria-modal="true" aria-labelledby="estimate-widget-title" aria-hidden="true">
      <section class="estimate-widget-panel" tabindex="-1">
        <button class="estimate-widget-close" type="button" aria-label="Close calculator">×</button>
        <div class="estimate-widget-heading"><span class="estimate-widget-kicker">Speed Technolabs · Project planner</span><h2 id="estimate-widget-title">Cost &amp; time calculator</h2><p>Choose a few options for an instant estimate.</p></div>
        <div class="estimate-widget-content">
          <form class="estimate-widget-form" id="estimate-widget-form">
            <label>Project type<select id="widget-project"><option value="landing" data-min="5000" data-max="12000" data-days-min="3" data-days-max="5">Landing page / Portfolio</option><option value="business" data-min="15000" data-max="35000" data-days-min="7" data-days-max="14">Business / Corporate website</option><option value="ecommerce" data-min="25000" data-max="65000" data-days-min="14" data-days-max="28">E-commerce store</option><option value="webapp" data-min="60000" data-max="150000" data-days-min="28" data-days-max="56">Custom web app / Portal</option></select></label>
            <label>Additional pages <span class="estimate-widget-hint">outside base package</span><input id="widget-pages" type="number" min="0" max="25" value="0"><small>₹1,000–₹2,500 per page</small></label>
            <fieldset><legend>Design</legend><label class="estimate-widget-choice"><input type="radio" name="widget-design" value="template" checked>Ready-made template <small>included</small></label><label class="estimate-widget-choice"><input type="radio" name="widget-design" value="custom">Custom UI/UX <small>+₹8,000–₹20,000 · +4–7 days</small></label></fieldset>
            <fieldset><legend>Extra features</legend><div class="estimate-widget-addons">
              <label><input class="widget-addon" type="checkbox" data-min="3000" data-max="5000" data-days-min="1" data-days-max="2">Payment gateway <small>₹3k–₹5k · +1–2d</small></label>
              <label><input class="widget-addon" type="checkbox" data-min="3000" data-max="6000" data-days-min="2" data-days-max="2">On-page SEO <small>₹3k–₹6k · +2d</small></label>
              <label><input class="widget-addon" type="checkbox" data-min="5000" data-max="12000" data-days-min="3" data-days-max="5">Admin panel / CMS <small>₹5k–₹12k · +3–5d</small></label>
              <label><input class="widget-addon" type="checkbox" data-min="3000" data-max="5000" data-days-min="2" data-days-max="2">Multi-language <small>₹3k–₹5k · +2d</small></label>
              <label><input class="widget-addon" type="checkbox" data-min="3000" data-max="7000" data-days-min="3" data-days-max="3">Content &amp; stock images <small>₹3k–₹7k · +3d</small></label>
              <label><input class="widget-addon" type="checkbox" data-min="4000" data-max="8000" data-days-min="2" data-days-max="3">Booking system <small>₹4k–₹8k · +2–3d</small></label>
              <label><input class="widget-addon" type="checkbox" data-min="3500" data-max="6000" data-days-min="0" data-days-max="0">Domain &amp; hosting (1 year) <small>₹3.5k–₹6k</small></label>
            </div></fieldset>
            <label class="estimate-widget-express"><input id="widget-express" type="checkbox"><span>Request express delivery<small>+25–30% cost · 2-week target subject to scope review</small></span></label>
          </form>
          <aside class="estimate-widget-result" aria-live="polite" aria-atomic="true"><span class="estimate-widget-kicker">YOUR PROJECT ESTIMATE</span><h3 id="widget-result-name">Landing page / Portfolio</h3><span class="estimate-widget-label">Estimated cost</span><strong id="widget-result-cost">₹5,000 – ₹12,000</strong><span class="estimate-widget-label">Estimated time</span><strong class="estimate-widget-time" id="widget-result-time">3–5 days</strong><p id="widget-result-note">Final price and timing are confirmed after we review your requirements.</p><a class="estimate-widget-cta" href="query.html?v=site-v5">Discuss this estimate <span aria-hidden="true">↗</span></a><small class="estimate-widget-disclaimer">Indicative estimate only.</small></aside>
        </div>
      </section>
    </div>`;
  document.body.appendChild(root);

  const backdrop = root.querySelector('.estimate-widget-backdrop');
  const panel = root.querySelector('.estimate-widget-panel');
  const trigger = root.querySelector('.estimate-widget-trigger');
  const close = root.querySelector('.estimate-widget-close');
  const open = () => {
    backdrop.classList.add('is-open');
    backdrop.setAttribute('aria-hidden', 'false');
    document.body.classList.add('estimate-widget-lock');
    close.focus();
  };
  const dismiss = () => {
    backdrop.classList.remove('is-open');
    backdrop.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('estimate-widget-lock');
    trigger.focus();
  };
  trigger.addEventListener('click', open);
  close.addEventListener('click', dismiss);
  backdrop.addEventListener('click', event => { if (event.target === backdrop) dismiss(); });
  document.addEventListener('keydown', event => {
    if (!backdrop.classList.contains('is-open')) return;
    if (event.key === 'Escape') {
      dismiss();
      return;
    }
    if (event.key === 'Tab') {
      const focusable = panel.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])');
      if (focusable.length === 0) return;
      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    }
  });
  document.querySelectorAll('[data-open-estimate]').forEach(link => link.addEventListener('click', event => { event.preventDefault(); open(); }));

  const form = root.querySelector('#estimate-widget-form');
  const money = value => '\u20B9' + Math.round(value).toLocaleString('en-IN');
  const duration = (minimum, maximum) => maximum <= 14 ? minimum + (minimum === maximum ? ' days' : '\u2013' + maximum + ' days') : Math.max(1, Math.floor(minimum / 7)) + '\u2013' + Math.ceil(maximum / 7) + ' weeks';
  const update = () => {
    const project = root.querySelector('#widget-project');
    const option = project.options[project.selectedIndex];
    const countInput = root.querySelector('#widget-pages');
    const count = Math.max(0, Math.min(25, Number.parseInt(countInput.value, 10) || 0));
    countInput.value = String(count);
    let minimum = Number(option.dataset.min) + count * 1000;
    let maximum = Number(option.dataset.max) + count * 2500;
    let daysMin = Number(option.dataset.daysMin);
    let daysMax = Number(option.dataset.daysMax);
    if (root.querySelector('input[name="widget-design"]:checked').value === 'custom') { minimum += 8000; maximum += 20000; daysMin += 4; daysMax += 7; }
    root.querySelectorAll('.widget-addon:checked').forEach(addon => {
      minimum += Number(addon.dataset.min); maximum += Number(addon.dataset.max);
      daysMin += Number(addon.dataset.daysMin); daysMax += Number(addon.dataset.daysMax);
    });
    const express = root.querySelector('#widget-express').checked;
    if (express) { minimum *= 1.25; maximum *= 1.30; }
    const projectName = option.textContent;
    const costText = money(minimum) + ' \u2013 ' + money(maximum) + (option.value === 'webapp' ? '+' : '');
    const timeText = express
      ? (daysMax > 14
        ? '2-week target*'
        : duration(Math.max(2, Math.floor(daysMin * 0.7)), Math.max(2, Math.ceil(daysMax * 0.7))) + '*')
      : duration(daysMin, daysMax);
    root.querySelector('#widget-result-name').textContent = projectName;
    root.querySelector('#widget-result-cost').textContent = costText;
    root.querySelector('#widget-result-time').textContent = timeText;
    root.querySelector('#widget-result-note').textContent = express
      ? (daysMax > 14
        ? 'Express adds 25–30% to cost. The two-week target is confirmed after scope review.'
        : 'Express adds 25–30% to cost for priority scheduling. Final timing is confirmed after scope review.')
      : 'Includes the selected design and features. Final timing is confirmed after scope review.';
    const ctaLink = root.querySelector('.estimate-widget-cta');
    if (ctaLink) {
      const summary = 'Project estimate: ' + projectName + ' | Cost: ' + costText + ' | Timeline: ' + timeText + (express ? ' (Express delivery)' : '');
      ctaLink.href = 'query.html?v=site-v5&estimate=' + encodeURIComponent(summary);
    }
  };
  form.addEventListener('input', update);
  form.addEventListener('change', update);
  update();
})();
