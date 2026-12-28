<?php
if (!defined('ABSPATH')) {
    exit;
}

class MG_Manufacturing_Email extends WC_Email {

    public function __construct() {
        $this->id             = 'mg_manufacturing';
        $this->customer_email = true;
        $this->title          = 'Gyártás alatt értesítő (vevőnek)';
        $this->description    = 'Ezt az emailt kapja a vevő, amikor a rendelése "Gyártás alatt" státuszra vált.';
        $this->subject        = 'Rendelésedet gyártjuk! – {site_title} (#{order_number})';
        $this->heading        = 'Rendelésedet gyártjuk!';

        $this->template_html  = '';
        $this->template_plain = '';

        // A tárgyban és a fejlécben használható helyőrzők; az értéküket a trigger() adja.
        $this->placeholders = array(
            '{order_date}'   => '',
            '{order_number}' => '',
        );

        add_action('woocommerce_order_status_manufacturing_notification', array($this, 'trigger'), 10, 2);

        parent::__construct();

        // Mentett levéltípus nélkül a WooCommerce sima szöveget küldene.
        if (!$this->email_type) {
            $this->email_type = 'html';
        }
    }

    public function init_form_fields() {
        $this->form_fields = array(
            'enabled' => array(
                'title'   => 'Engedélyezve',
                'type'    => 'checkbox',
                'label'   => 'Email engedélyezése',
                'default' => 'yes',
            ),
            'subject' => array(
                'title'       => 'Tárgy',
                'type'        => 'text',
                'desc_tip'    => true,
                'placeholder' => $this->subject,
                'default'     => '',
            ),
            'heading' => array(
                'title'       => 'Fejléc',
                'type'        => 'text',
                'desc_tip'    => true,
                'placeholder' => $this->heading,
                'default'     => '',
            ),
            'email_type' => array(
                'title'       => 'E-mail típusa',
                'type'        => 'select',
                'description' => 'A kiküldött levél formátuma.',
                'default'     => 'html',
                'class'       => 'email_type wc-enhanced-select',
                'options'     => $this->get_email_type_options(),
                'desc_tip'    => true,
            ),
        );
    }

    public function trigger($order_id, $order = null) {
        if (!$order_id) {
            return;
        }

        if (!$order instanceof WC_Order) {
            $order = wc_get_order($order_id);
        }

        if (!$order) {
            return;
        }

        $this->object = $order;
        $this->recipient = $order->get_billing_email();
        $this->placeholders['{order_date}'] = $order->get_date_created() ? wc_format_datetime($order->get_date_created()) : '';
        $this->placeholders['{order_number}'] = $order->get_order_number();

        if (!$this->is_enabled() || !$this->get_recipient()) {
            return;
        }

        $this->send($this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments());
    }

    public function get_content_html() {
        $order = $this->object;
        if (!$order instanceof WC_Order) {
            return '';
        }

        ob_start();
        do_action('woocommerce_email_header', $this->get_heading(), $this);
        ?>
        <p>Kedves <?php echo esc_html($order->get_billing_first_name()); ?>!</p>
        <p>Örömmel értesítünk, hogy <strong>#<?php echo esc_html($order->get_order_number()); ?></strong> számú rendelésedet megkaptuk és a gyártás megkezdődött.</p>
        <p>Amint elkészül, azonnal értesítünk a szállítás megindításáról.</p>
        <?php do_action('woocommerce_email_order_details', $order, false, false, $this); ?>
        <?php do_action('woocommerce_email_footer', $this); ?>
        <?php
        return ob_get_clean();
    }

    public function get_content_plain() {
        $order = $this->object;
        if (!$order instanceof WC_Order) {
            return '';
        }
        ob_start();
        do_action('woocommerce_email_order_details', $order, false, true, $this);
        $details = trim((string) ob_get_clean());
        // A „Ft” kódolt betűkből áll (&#70;&#116;), ezeket a WooCommerce a sima
        // szövegből kiszűrné. A <, > és & kódja marad, különben tagnek látszana.
        $details = preg_replace_callback('/&#0*(\d+);/', static function ($entity) {
            return in_array((int) $entity[1], array(38, 60, 62), true) ? $entity[0] : html_entity_decode($entity[0], ENT_QUOTES, 'UTF-8');
        }, $details);

        $text  = 'Kedves ' . $order->get_billing_first_name() . '!' . "\n\n";
        $text .= 'Rendelésedet (#' . $order->get_order_number() . ') megkaptuk, a gyártás megkezdődött.' . "\n\n";
        $text .= 'Amint elkészül, értesítünk a szállítás megindításáról.' . "\n\n";
        if ($details !== '') {
            $text .= $details . "\n\n";
        }
        $text .= 'Üdvözlettel,' . "\n" . get_bloginfo('name');
        return $text;
    }
}
