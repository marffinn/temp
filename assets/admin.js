jQuery(function($){
  function openModal(id) {
    var modal = $('#' + id);
    if (!modal.length) return;
    modal.addClass('is-open').attr('aria-hidden', 'false');
    $('body').addClass('pdl-modal-open');
    modal.find('input:not([type=hidden]), textarea, select').filter(':visible').first().trigger('focus');
  }
  function closeModal(modal) {
    modal.removeClass('is-open').attr('aria-hidden', 'true');
    if (!$('.pdl-modal.is-open').length) $('body').removeClass('pdl-modal-open');
  }

  // Drag-and-drop ordering for the dashboard's PDF table.
  // Initialize only after jQuery UI Sortable is available; fail visibly rather than
  // leaving decorative handles that appear draggable but do nothing.
  $('.pdl-documents-table tbody').each(function(){
    var $tbody = $(this);
    var $table = $tbody.closest('.pdl-documents-table');
    var $panel = $table.closest('.pdl-list-panel');
    var listId = $panel.find('.pdl-list-name-form [name="list_id"]').val();
    var $status = $panel.find('.pdl-reorder-status');

    if (!$.fn.sortable) {
      $status.text('Drag-and-drop could not start: the sorting script did not load. Reload the dashboard or check for an optimization-plugin JavaScript conflict.').addClass('is-error');
      return;
    }

    if (!listId) {
      $status.text('Drag-and-drop could not start: PDF list ID is missing.').addClass('is-error');
      return;
    }

    $tbody.sortable({
      items: 'tr[data-document-id]',
      handle: '.pdl-drag-handle',
      axis: 'y',
      tolerance: 'pointer',
      cursor: 'grabbing',
      opacity: 0.85,
      placeholder: 'pdl-sortable-placeholder',
      forcePlaceholderSize: true,
      helper: function(e, row) {
        var cells = row.children();
        var clone = row.clone();
        clone.children().each(function(i){ $(this).width(cells.eq(i).outerWidth()); });
        return clone;
      },
      start: function(e, ui) {
        ui.placeholder.height(ui.item.outerHeight());
      },
      update: function(){
        var ids = $tbody.children('tr[data-document-id]').map(function(){ return $(this).data('document-id'); }).get();
        $status.text('Saving PDF order…').removeClass('is-error');
        $.post(PDLAdmin.ajaxUrl, {
          action: 'pdl_reorder_documents',
          nonce: PDLAdmin.reorderNonce,
          list_id: listId,
          document_ids: ids
        }).done(function(r){
          $status.text(r.success ? 'PDF order saved.' : (r.data && r.data.message ? r.data.message : 'Could not save PDF order.'));
          if (!r.success) $status.addClass('is-error');
        }).fail(function(xhr){
          var r = xhr.responseJSON;
          $status.text(r && r.data && r.data.message ? r.data.message : 'Could not save PDF order. Please refresh and try again.').addClass('is-error');
        });
      }
    });
  });

  var searchTimer = null;
  $(document).on('input', '#pdl-admin-search-input', function(){
    var term = $(this).val();
    clearTimeout(searchTimer);
    searchTimer = setTimeout(function(){
      if (term.length < 2) { $('#pdl-admin-search-results').empty(); return; }
      $('#pdl-admin-search-results').html('<p class="pdl-search-loading">Searching PDFs…</p>');
      $.post(PDLAdmin.ajaxUrl, {action:'pdl_admin_search', nonce:PDLAdmin.nonce, term:term})
        .done(function(r){ if(r.success) $('#pdl-admin-search-results').html(r.data.html); })
        .fail(function(){ $('#pdl-admin-search-results').html('<p class="pdl-search-empty">Search failed. Please try again.</p>'); });
    }, 250);
  });

  function updateEmailPreview(){
    var list = 'Example PDF list';
    var updateLabel = $('[name="update_label"]').val() || 'A PDF was updated';
    var unsubscribeLabel = $('[name="unsubscribe_label"]').val() || 'Unsubscribe';
    var changes = updateLabel + ': Example document';
    var subject = $('[name="subject"]').val() || '';
    var body = $('[name="message"]').val() || '';
    function replaceAll(s, key, value){ return s.split(key).join(value); }
    subject = replaceAll(subject, '{list}', list);
    body = replaceAll(body, '{list}', list);
    body = replaceAll(body, '{changes}', changes);
    body = replaceAll(body, '{unsubscribe}', unsubscribeLabel + ': https://example.com/unsubscribe');
    body = replaceAll(body, '{page_url}', window.location.origin + '/');
    $('#pdl-email-preview-subject').text(subject);
    $('#pdl-email-preview-body').text(body);
  }
  $(document).on('input', '[name="subject"], [name="message"], [name="update_label"], [name="unsubscribe_label"]', updateEmailPreview);
  if ($('#pdl-email-preview-body').length) updateEmailPreview();

  var docToOpen = $('.pdl-admin-wrap').data('open-doc');
  if (docToOpen) openModal('pdl-edit-' + docToOpen);

  $(document).on('click', '.pdl-select-pdf', function(e){
    e.preventDefault();
    var button = $(this);
    var frame = wp.media({
      title: 'Select a PDF',
      button: {text: 'Use this PDF'},
      library: {type: 'application/pdf'},
      multiple: false
    });
    frame.on('select', function(){
      var file = frame.state().get('selection').first().toJSON();
      button.closest('form').find('.pdl-attachment-id').val(file.id);
      button.find('.pdl-selected-name').text(file.filename || file.title || 'PDF selected');
    });
    frame.open();
  });

  $(document).on('click', '.pdl-edit-trigger', function(){
    openModal($(this).data('modal'));
  });
  $(document).on('click', '[data-modal-close]', function(){
    closeModal($(this).closest('.pdl-modal'));
  });
  $(document).on('keydown', function(e){
    if (e.key === 'Escape') closeModal($('.pdl-modal.is-open'));
  });
  $(document).on('click', '.pdl-copy-shortcode', function(){
    var button = $(this), value = button.attr('data-copy');
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(value).then(function(){
        button.text('Copied').addClass('is-copied');
        setTimeout(function(){button.text('Copy').removeClass('is-copied');}, 1500);
      });
    } else {
      var field = $('<textarea>').val(value).appendTo('body').trigger('select');
      document.execCommand('copy'); field.remove();
      button.text('Copied');
      setTimeout(function(){button.text('Copy');}, 1500);
    }
  });
});