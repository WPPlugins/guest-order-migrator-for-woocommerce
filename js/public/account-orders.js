jQuery(document).ready(function($) {
  let is_migrating_orders = false;

  $('#migrate-guest-orders').on('click', function(e) {
    e.preventDefault();

    if (!is_migrating_orders) {
      is_migrating_orders = true;

      if (confirm('Are you sure you want to migrate your guest orders to your account?')) {
        $(this).html('<span class="spinner"></span>');

        let ajax_url = account_orders_object.ajax_url;
        let nonce    = account_orders_object.nonce;

        // Trigger AJAX migration
        $.post(ajax_url, {
          action: 'migrate_guest_orders',
          nonce: nonce
        }, function(response) {
          if (response.success) {
            alert(response.data.message);

            location.reload();
          } else {
            $('#migrate-guest-orders').html("Migrate Now");

            is_migrating_orders = false;

            alert(response.data.message);
          }
        }).fail(function(xhr, status, error) {
          $('#migrate-guest-orders').html("Migrate Now");

          if (xhr.status === 403) {
            alert('Forbidden');
          } else {
            alert('An unexpected error occurred: ' + error);
          }

          is_migrating_orders = false;
        });
      }
    }
  });
});