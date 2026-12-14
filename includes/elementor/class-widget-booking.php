<?php
defined('ABSPATH') || exit;

/** Elementor widget around [mcerb_booking]. Style controls set CSS custom properties the plugin CSS reads. */
class MCERB_Widget_Booking extends \Elementor\Widget_Base {

    public function get_name() {
        return 'mcerb-booking-calendar';
    }

    public function get_title() {
        return __('Booking calendar', 'mcerb');
    }

    public function get_icon() {
        return 'eicon-calendar';
    }

    public function get_categories() {
        return ['general'];
    }

    public function get_keywords() {
        return ['booking', 'room', 'calendar', 'reservation'];
    }

    public function get_script_depends() {
        return ['mcerb'];
    }

    public function get_style_depends() {
        return ['mcerb'];
    }

    protected function register_controls() {
        $rooms = [0 => __('First room', 'mcerb')];
        foreach (MCERB_Rooms::all() as $r) {
            $rooms[$r['id']] = $r['name'];
        }
        $this->start_controls_section('content', ['label' => __('Booking', 'mcerb')]);
        $this->add_control('room', ['label' => __('Room', 'mcerb'), 'type' => \Elementor\Controls_Manager::SELECT, 'options' => $rooms, 'default' => 0,
            'description' => __('Guests can still switch rooms when there is more than one.', 'mcerb')]);
        $this->end_controls_section();
        $this->style_controls();
    }

    /** Colour and type controls every plugin widget shares. */
    protected function style_controls() {
        $this->start_controls_section('style', ['label' => __('Colours', 'mcerb'), 'tab' => \Elementor\Controls_Manager::TAB_STYLE]);
        $vars = [
            'accent'      => [__('Buttons and chosen hours', 'mcerb'), '--mcerb-accent'],
            'accent_text' => [__('Text on buttons', 'mcerb'), '--mcerb-on-accent'],
            'ink'         => [__('Text', 'mcerb'), '--mcerb-ink'],
            'muted'       => [__('Quiet text', 'mcerb'), '--mcerb-muted'],
            'surface'     => [__('Boxes', 'mcerb'), '--mcerb-surface'],
            'line'        => [__('Lines', 'mcerb'), '--mcerb-line'],
            'taken'       => [__('Unavailable hours', 'mcerb'), '--mcerb-taken'],
        ];
        foreach ($vars as $key => $v) {
            $this->add_control($key, ['label' => $v[0], 'type' => \Elementor\Controls_Manager::COLOR,
                'selectors' => ['{{WRAPPER}} .mcerb' => $v[1] . ': {{VALUE}};']]);
        }
        $this->add_control('radius', ['label' => __('Corner radius', 'mcerb'), 'type' => \Elementor\Controls_Manager::SLIDER,
            'range' => ['px' => ['min' => 0, 'max' => 24]], 'selectors' => ['{{WRAPPER}} .mcerb' => '--mcerb-radius: {{SIZE}}px;']]);
        $this->end_controls_section();

        $this->start_controls_section('type', ['label' => __('Type', 'mcerb'), 'tab' => \Elementor\Controls_Manager::TAB_STYLE]);
        $this->add_group_control(\Elementor\Group_Control_Typography::get_type(), ['name' => 'body_typo', 'label' => __('Text', 'mcerb'), 'selector' => '{{WRAPPER}} .mcerb']);
        $this->add_group_control(\Elementor\Group_Control_Typography::get_type(), ['name' => 'head_typo', 'label' => __('Headings', 'mcerb'), 'selector' => '{{WRAPPER}} .mcerb .mcerb-h, {{WRAPPER}} .mcerb h3']);
        $this->end_controls_section();
    }

    protected function render() {
        echo MCERB_Frontend::render(['room' => (int) $this->get_settings_for_display('room')]); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside
    }
}

/** Elementor widget around [mcerb_account]: log in, create an account, and the Guest's bookings. */
class MCERB_Widget_Account extends MCERB_Widget_Booking {

    public function get_name() {
        return 'mcerb-account';
    }

    public function get_title() {
        return __('My bookings', 'mcerb');
    }

    public function get_icon() {
        return 'eicon-lock-user';
    }

    public function get_keywords() {
        return ['account', 'login', 'register', 'my bookings'];
    }

    protected function register_controls() {
        $this->style_controls();
    }

    protected function render() {
        echo MCERB_Account::render(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside
    }
}
