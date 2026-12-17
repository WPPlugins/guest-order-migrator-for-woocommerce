jQuery(document).ready(function($) {
  const { __, _x, _n, _nx } = wp.i18n;
  let is_sending_confirmation = false;

  $('#confirm-guest-order-email').on('click', function(e) {
    e.preventDefault();

    if (is_sending_confirmation) {
      return;
    }

    is_sending_confirmation = true;
    $(this).html('<span class="spinner"></span>');

    let ajax_url = account_orders_object.ajax_url;
    let nonce    = account_orders_object.nonce;
    let link     = $(this);

    $.post(ajax_url, {
      action: 'gomfw_send_confirmation',
      nonce: nonce
    }, function(response) {
      if (response.success) {
        link.closest('.woocommerce-message, .woocommerce-info, .woocommerce-error').html(response.data.message);
      } else {
        link.html(__('Confirm email address', 'guest-order-migrator-for-woocommerce'));
        is_sending_confirmation = false;
        alert(response.data.message);
      }
    }).fail(function(xhr, status, error) {
      link.html(__('Confirm email address', 'guest-order-migrator-for-woocommerce'));

      if (xhr.status === 403) {
        alert(__('Forbidden', 'guest-order-migrator-for-woocommerce'));
      } else {
        alert(__('An unexpected error occurred: ', 'guest-order-migrator-for-woocommerce') + error);
      }

      is_sending_confirmation = false;
    });
  });
});
