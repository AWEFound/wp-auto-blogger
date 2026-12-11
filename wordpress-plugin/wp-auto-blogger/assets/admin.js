/* WP Auto-Blogger v2.0.0 — dashboard + composer.
 * Composer: click 1 optimises and fills the editable SEO panel;
 * click 2 publishes with those (edited) settings, then indexes.
 * Dashboard / Connections / SEO Tools / Media handlers below.
 */
jQuery(function ($) {
  var $log = $('#wpab-log');
  var $result = $('#wpab-result');
  var $btn = $('#wpab-send');
  var seoReady = false;
  var seoData = null;

  function esc(s) { return $('<div>').text(s == null ? '' : s).html(); }
  function log(msg, ok) {
    if (!$log.length) return;
    $log.append('<div class="wpab-log-line">' + (ok === false ? '❌ ' : '✅ ') + msg + '</div>');
    $log.scrollTop($log[0].scrollHeight);
  }
  function fail(msg) {
    log(msg, false);
    $result.html('<div class="notice notice-error"><p><strong>Failed:</strong> ' + esc(msg) + '</p></div>');
    $btn.prop('disabled', false).text('🚀 Optimize & Send to WordPress');
    seoReady = false;
  }
  function counts() {
    $('#wpab-seo-title-count').text(($('#wpab-seo-title').val() || '').length + ' chars (aim 50–60)');
    $('#wpab-seo-meta-count').text(($('#wpab-seo-meta').val() || '').length + ' chars (aim 145–155)');
  }

  $('input[name="wpab-mode"]').on('change', function () {
    $('#wpab-schedule-fields').toggle($('input[name="wpab-mode"]:checked').val() === 'schedule');
  });
  $(document).on('input', '#wpab-seo-title, #wpab-seo-meta', counts);

  // Featured image picker (Media Library).
  $('#wpab-pick-image').on('click', function () {
    if (typeof wp === 'undefined' || !wp.media) { alert('Media Library is not available on this page.'); return; }
    var frame = wp.media({ title: 'Choose featured image', multiple: false, library: { type: 'image' } });
    frame.on('select', function () {
      var att = frame.state().get('selection').first().toJSON();
      $('#wpab-image-id').val(att.id);
      $('#wpab-image-alt').val(att.alt || '');
      $('#wpab-image-preview').html(att.sizes && att.sizes.thumbnail ? '<img src="' + att.sizes.thumbnail.url + '" alt="">' : esc(att.filename || ''));
      $('#wpab-remove-image').show();
    });
    frame.open();
  });
  $('#wpab-remove-image').on('click', function () {
    $('#wpab-image-id').val(''); $('#wpab-image-preview').empty(); $(this).hide();
  });

  function doPublish(mode) {
    $.post(WPAB.ajaxUrl, {
      action: 'wpab_publish', nonce: WPAB.nonce, mode: mode,
      date: $('#wpab-date').val(), time: $('#wpab-time').val(),
      seo_title: $('#wpab-seo-title').val(), seo_slug: $('#wpab-seo-slug').val(),
      seo_kw: $('#wpab-seo-kw').val(), seo_meta: $('#wpab-seo-meta').val(),
      seo_excerpt: $('#wpab-seo-excerpt').val(), seo_canonical: $('#wpab-seo-canonical').val(),
      seo_robots: $('#wpab-seo-robots').val(), seo_og_title: $('#wpab-seo-og-title').val(),
      seo_og_desc: $('#wpab-seo-og-desc').val(), seo_tw_title: $('#wpab-seo-tw-title').val(),
      seo_tw_desc: $('#wpab-seo-tw-desc').val(),
      image_id: $('#wpab-image-id').val(), image_alt: $('#wpab-image-alt').val()
    }).done(function (res2) {
      if (!res2.success) { fail(res2.data.message || 'WordPress publish failed.'); return; }
      var post = res2.data.post;
      log('WordPress ' + post.status + ': ' + post.link);
      log('Indexing Status…');
      $.post(WPAB.ajaxUrl, { action: 'wpab_index', nonce: WPAB.nonce })
        .done(function (res3) {
          if (!res3.success) { fail(res3.data.message || 'Indexing check failed.'); return; }
          log(res3.data.note);
          var html = '<div class="notice notice-success"><p><strong>Done.</strong></p>'
            + '<p><strong>Post URL:</strong> <a href="' + post.link + '" target="_blank" rel="noopener">' + post.link + '</a></p>'
            + '<p><strong>Status:</strong> <code>' + post.status + '</code></p>';
          if (mode === 'schedule') html += '<p><strong>Scheduled for:</strong> <code>' + post.date + '</code> (site local time)</p>';
          html += '<p><strong>Focus Keyword:</strong> <code>' + esc(res2.data.seo.focus_keyword) + '</code></p>'
            + '<p><strong>Meta Description:</strong> ' + esc(res2.data.seo.meta_description) + '</p>'
            + '<p><strong>Indexing:</strong> ' + esc(res3.data.note) + '</p>';
          (res3.data.results || []).forEach(function (r) {
            html += '<p>' + (r.ok ? '✅' : '⚠️') + ' <strong>' + esc(r.provider) + '</strong> — ' + esc(r.detail) + '</p>';
          });
          html += '<details><summary>HTML preview</summary><div class="wpab-preview">' + (seoData ? seoData.html_preview : '') + '</div></details></div>';
          $result.html(html);
          $btn.prop('disabled', false).text('🚀 Optimize & Send to WordPress');
          seoReady = false;
        })
        .fail(function () { fail('Indexing request failed (network error).'); });
    }).fail(function () { fail('WordPress publish request failed (network error).'); });
  }

  $btn.on('click', function () {
    if (seoReady) { $btn.prop('disabled', true).text('Publishing…'); doPublish($('input[name="wpab-mode"]:checked').val()); return; }
    var raw = $('#wpab-raw').val().trim();
    if (raw.length < 50) { alert('Paste some notes or a draft first (at least 50 characters).'); return; }
    $btn.prop('disabled', true).text('Optimizing…');
    $log.empty(); $result.empty();
    log('Checking configuration…');
    log('Fetching existing posts for internal links…');
    $.post(WPAB.ajaxUrl, { action: 'wpab_optimize', nonce: WPAB.nonce, raw: raw })
      .done(function (res) {
        if (!res.success) { fail(res.data.message || 'Optimisation failed.'); return; }
        seoData = res.data;
        log('Optimised: “' + seoData.title + '” (keyword: ' + seoData.focus_keyword + ', ' + seoData.internal_links + ' existing post(s) for internal links).');
        log('Generating Schema (FAQPage JSON-LD)…');
        $('#wpab-seo-title').val(seoData.title);
        $('#wpab-seo-slug').val(seoData.slug);
        $('#wpab-seo-kw').val(seoData.focus_keyword);
        $('#wpab-seo-meta').val(seoData.meta_description);
        $('#wpab-seo-excerpt').val(seoData.excerpt);
        $('#wpab-seo-panel').show();
        counts();
        log('Review the SEO settings below, edit anything, then click the button again to publish.');
        $btn.prop('disabled', false).text('✅ Publish with these SEO settings');
        seoReady = true;
      })
      .fail(function () { fail('Optimisation request failed (network error).'); });
  });

  // -- Connections: Test buttons (Dashboard + Connections page) ----------
  $(document).on('click', '.wpab-test-btn', function () {
    var $b = $(this), provider = $b.data('provider');
    var $out = $('.wpab-test-result[data-provider="' + provider + '"]');
    $b.prop('disabled', true).text('Testing…');
    $.post(WPAB.ajaxUrl, { action: 'wpab_test_connection', nonce: WPAB.nonce, provider: provider })
      .done(function (res) {
        var ok = res.success, detail = ok ? res.data.detail : (res.data.detail || res.data.message || 'Test failed.');
        $out.html((ok ? '✅ ' : '❌ ') + esc(detail));
        $b.prop('disabled', false).text('Test');
      })
      .fail(function () { $out.text('❌ Test request failed (network error).'); $b.prop('disabled', false).text('Test'); });
  });

  // -- SEO Tools: analyse + manual index ----------------------------------
  $('#wpab-analyse-btn').on('click', function () {
    var id = $('#wpab-analyse-select').val();
    $('#wpab-analyse-result').html('<p>Analysing…</p>');
    $.post(WPAB.ajaxUrl, { action: 'wpab_analyse_post', nonce: WPAB.nonce, post_id: id })
      .done(function (res) {
        if (!res.success) { $('#wpab-analyse-result').html('<div class="notice notice-error"><p>' + esc(res.data.message) + '</p></div>'); return; }
        var d = res.data, html = '<h3>SEO score: ' + d.score + '/100 — ' + esc(d.title) + '</h3><table class="widefat striped"><tbody>';
        d.checks.forEach(function (c) { html += '<tr><td>' + (c.pass ? '✅' : '❌') + ' ' + esc(c.label) + '</td><td>' + esc(c.detail || '') + '</td></tr>'; });
        $('#wpab-analyse-result').html(html + '</tbody></table>');
      })
      .fail(function () { $('#wpab-analyse-result').html('<p>Analyse request failed.</p>'); });
  });
  $('#wpab-manual-index-btn').on('click', function () {
    var id = $('#wpab-analyse-select').val();
    $('#wpab-analyse-result').html('<p>Submitting for indexing…</p>');
    $.post(WPAB.ajaxUrl, { action: 'wpab_manual_index', nonce: WPAB.nonce, post_id: id })
      .done(function (res) {
        if (!res.success) { $('#wpab-analyse-result').html('<div class="notice notice-error"><p>' + esc(res.data.message) + '</p></div>'); return; }
        $('#wpab-analyse-result').html('<div class="notice notice-success"><p>' + esc(res.data.note) + '</p></div>');
      })
      .fail(function () { $('#wpab-analyse-result').html('<p>Indexing request failed.</p>'); });
  });

  // -- Media: save alt text -------------------------------------------------
  $(document).on('click', '.wpab-alt-save', function () {
    var id = $(this).data('id');
    var $status = $('.wpab-alt-status[data-id="' + id + '"]');
    var alt = $('.wpab-alt-input[data-id="' + id + '"]').val();
    $status.text('Saving…');
    $.post(WPAB.ajaxUrl, { action: 'wpab_save_alt', nonce: WPAB.nonce, id: id, alt: alt })
      .done(function (res) { $status.text(res.success ? '✅ Saved' : '❌ ' + (res.data.message || 'Failed')); })
      .fail(function () { $status.text('❌ Request failed'); });
  });

  // -- Updates: Check for updates now --------------------------------------
  $('#wpab-check-updates-btn').on('click', function () {
    var $r = $('#wpab-check-updates-result');
    $r.text('Checking GitHub…');
    $.post(WPAB.ajaxUrl, { action: 'wpab_check_updates', nonce: WPAB.nonce })
      .done(function (res) {
        if (!res.success) { $r.text('❌ ' + (res.data.message || 'Check failed.')); return; }
        var d = res.data;
        $r.text(d.update_available
          ? '🔄 Update available: v' + d.latest + ' (you have v' + d.current + '). Go to Plugins → Update Now.'
          : '✅ You are up to date on v' + d.current + '.');
      })
      .fail(function () { $r.text('❌ Check request failed.'); });
  });

  // -- IndexNow: generate a random 32-char hex key ------------------------
  $('#wpab-generate-indexnow-btn').on('click', function () {
    var bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    var key = Array.prototype.map.call(bytes, function (b) {
      return ('0' + b.toString(16)).slice(-2);
    }).join('');
    $('input[name="wpab_settings[indexnow_key]"]').val(key);
  });

  // -- Dashboard tabs (Site Kit-style) -------------------------------------
  $('.wpab-sk-tab').on('click', function () {
    var tab = $(this).data('tab');
    $('.wpab-sk-tab').removeClass('is-active');
    $(this).addClass('is-active');
    $('.wpab-sk-panel').each(function () {
      var panel = $(this).data('panel');
      $(this).toggleClass('is-hidden', tab !== 'overview' && panel !== tab);
    });
  });
});
