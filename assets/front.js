jQuery(function($){
  function message($form, text, error){$form.find('.pdl-message').text(text).toggleClass('is-error',!!error);}

  // A page may contain several [pdf_list] shortcodes. Keep one shared search
  // control and one global subscription form for the entire page.
  var $libraries = $('.pdl-library');
  if ($libraries.length > 1) {
    $libraries.slice(1).find('.pdl-search-label, .pdl-subscribe').remove();
  }

  $(document).on('input', '.pdl-search', function(){
    var term=$(this).val();
    var $search=$(this);
    clearTimeout($search.data('pdlTimer'));
    $search.data('pdlTimer',setTimeout(function(){
      $('.pdl-library').each(function(){
        var $section=$(this);
        $.post(PDL.ajaxUrl,{
          action:'pdl_search',
          list_id:$section.data('list'),
          nonce:$section.data('nonce'),
          term:term
        }).done(function(r){
          if(r.success)$section.find('.pdl-results').html(r.data.html);
        });
      });
    },250));
  });

  $(document).on('submit','.pdl-subscribe-form',function(e){
    e.preventDefault();
    var $form=$(this),$section=$form.closest('.pdl-library');
    $.post(PDL.ajaxUrl,{
      action:'pdl_subscribe',
      list_id:$section.data('list'),
      nonce:$section.data('nonce'),
      email:$form.find('[name=email]').val()
    }).done(function(r){
      message($form,r.data.message,false);
    }).fail(function(xhr){
      var r=xhr.responseJSON;
      message($form,r&&r.data&&r.data.message?r.data.message:'Something went wrong. Please try again.',true);
    });
  });
});
