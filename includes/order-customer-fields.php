<?php
if (!defined('ABSPATH')) exit;

/** Shared top half of the order form and linked-invoice customer editor. */
function rumble_render_order_customer_fields(callable $value, $edit_order, bool $customer_only = false): void {
  $states = [
    'AL','AK','AZ','AR','CA','CO','CT','DE','DC','FL','GA','HI','ID','IL','IN','IA','KS','KY','LA','ME','MD',
    'MA','MI','MN','MS','MO','MT','NE','NV','NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC',
    'SD','TN','TX','UT','VT','VA','WA','WV','WI','WY',
  ];

  ?>
	      <div class="rumble-order-meta">
	        <label>In Hands Date<input <?php disabled($customer_only); ?> type="date" name="needed_by" value="<?php echo esc_attr($value('needed_by')); ?>"></label>
	        <label>Event Date<input <?php disabled($customer_only); ?> type="date" name="event_date" value="<?php echo esc_attr($value('event_date')); ?>"></label>
	        <?php rumble_render_employee_select('outside_sales', 'Outside Sales', $value('outside_sales'), $customer_only); ?>
	        <?php rumble_render_employee_select('inside_sales', 'Inside Sales', $value('inside_sales'), $customer_only); ?>
	        <?php rumble_render_employee_select('designer', 'Designer', $value('designer'), $customer_only); ?>
	      </div>

      <div class="rumble-order-grid">
        <fieldset>
          <legend>Customer / Billing</legend>
          <label>Company<input name="company" value="<?php echo esc_attr($value('company')); ?>" autocomplete="off" <?php if (!$customer_only): ?>data-rumble-customer-lookup<?php endif; ?>></label>
          <label>Job Name<input <?php wp_readonly($customer_only); ?> name="job_name" value="<?php echo esc_attr($value('job_name')); ?>"></label>
          <div class="rumble-two">
            <label>First Name<input name="buyer_first" value="<?php echo esc_attr($value('buyer_first')); ?>" autocomplete="off" <?php if (!$customer_only): ?>data-rumble-customer-lookup<?php endif; ?>></label>
            <label>Last Name<input name="buyer_last" value="<?php echo esc_attr($value('buyer_last')); ?>" autocomplete="off" <?php if (!$customer_only): ?>data-rumble-customer-lookup<?php endif; ?>></label>
          </div>
          <label>Street<input name="billing_street" value="<?php echo esc_attr($value('billing_street')); ?>"></label>
          <div class="rumble-three">
            <label>City<input name="billing_city" value="<?php echo esc_attr($value('billing_city')); ?>"></label>
            <label>State<select name="billing_state"><option value=""></option><?php foreach ($states as $state): ?><option <?php selected($value('billing_state'), $state); ?>><?php echo esc_html($state); ?></option><?php endforeach; ?></select></label>
            <label>Zip<input name="billing_zip" inputmode="numeric" pattern="[0-9]*" value="<?php echo esc_attr($value('billing_zip')); ?>" data-rumble-number-only></label>
          </div>
          <div class="rumble-two">
            <div><label>Phone<input type="tel" name="phone" inputmode="tel" maxlength="12" pattern="[0-9]{3}-[0-9]{3}-[0-9]{4}" placeholder="xxx-xxx-xxxx" value="<?php echo esc_attr($value('phone')); ?>" data-rumble-phone></label><p>Opted to receive text updates: <?php echo rumble_order_has_sms_consent($edit_order) ? 'Yes' : 'No'; ?></p></div>
            <?php rumble_render_email_fields($value('email'), 'email', $customer_only); ?>
          </div>
          <?php rumble_render_customer_colors_link(['company' => $value('company'), 'email' => $value('email')]); ?>
        </fieldset>

        <fieldset <?php disabled($customer_only); ?>>
          <legend>Shipping / Delivery</legend>
          <?php
            $fulfillment_method = '';
            if (rumble_order_truthy($value('pickup'))) $fulfillment_method = 'pickup';
            elseif (rumble_order_truthy($value('ship'))) $fulfillment_method = 'ship';
            elseif (rumble_order_truthy($value('deliver'))) $fulfillment_method = 'deliver';
          ?>
          <div class="rumble-check-row">
            <label><input type="checkbox" name="same_as_billing" <?php checked($value('same_as_billing'), '1'); ?>> Same as billing</label>
            <label><input type="radio" name="fulfillment_method" value="pickup" <?php checked($fulfillment_method, 'pickup'); ?>> Pickup</label>
            <?php if (!function_exists('rumble_shipping_is_available') || rumble_shipping_is_available()): ?><label><input type="radio" name="fulfillment_method" value="ship" <?php checked($fulfillment_method, 'ship'); ?>> Ship</label><?php endif; ?>
            <label><input type="radio" name="fulfillment_method" value="deliver" <?php checked($fulfillment_method, 'deliver'); ?>> Deliver</label>
          </div>
          <label>Ship To<input name="ship_to" value="<?php echo esc_attr($value('ship_to')); ?>"></label>
          <label>Street<input name="shipping_street" value="<?php echo esc_attr($value('shipping_street')); ?>"></label>
          <div class="rumble-three">
            <label>City<input name="shipping_city" value="<?php echo esc_attr($value('shipping_city')); ?>"></label>
            <label>State<select name="shipping_state"><option value=""></option><?php foreach ($states as $state): ?><option <?php selected($value('shipping_state'), $state); ?>><?php echo esc_html($state); ?></option><?php endforeach; ?></select></label>
            <label>Zip<input name="shipping_zip" inputmode="numeric" pattern="[0-9]*" value="<?php echo esc_attr($value('shipping_zip')); ?>" data-rumble-number-only></label>
          </div>
          <label>Delivery Notes<input name="delivery_notes" value="<?php echo esc_attr($value('delivery_notes')); ?>"></label>
          <label>Hard Deadline Reason<input name="hard_deadline_reason" value="<?php echo esc_attr($value('hard_deadline_reason')); ?>"></label>
        </fieldset>
      </div>

  <?php
}

