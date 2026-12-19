<?php
defined('ABSPATH') || exit;

/** Elementor widgets around the Event shortcodes. They share the booking widget's colour and type controls. */
abstract class MCERB_Widget_Event_Base extends MCERB_Widget_Booking {
    public function get_icon() {
        return 'eicon-calendar';
    }

    public function get_keywords() {
        return ['event', 'tickets', 'calendar'];
    }

    protected function category_control() {
        $cats = ['' => __('All categories', 'mcerb')];
        $terms = get_terms(['taxonomy' => MCERB_Events::TAX, 'hide_empty' => false]);
        foreach (is_array($terms) ? $terms : [] as $t) {
            $cats[$t->slug] = $t->name;
        }
        $this->add_control('category', ['label' => __('Category', 'mcerb'), 'type' => \Elementor\Controls_Manager::SELECT, 'options' => $cats, 'default' => '']);
    }
}

class MCERB_Widget_Next_Event extends MCERB_Widget_Event_Base {
    public function get_name() {
        return 'mcerb-next-event';
    }

    public function get_title() {
        return __('Next event', 'mcerb');
    }

    protected function register_controls() {
        $this->start_controls_section('content', ['label' => __('Next event', 'mcerb')]);
        $this->add_control('label', ['label' => __('Label', 'mcerb'), 'type' => \Elementor\Controls_Manager::TEXT, 'default' => __('Next event', 'mcerb')]);
        $this->category_control();
        $this->add_control('count', ['label' => __('How many Events', 'mcerb'), 'type' => \Elementor\Controls_Manager::NUMBER, 'min' => 1, 'max' => 6, 'default' => 1, 'description' => __('More than 1 makes a carousel.', 'mcerb')]);
        $this->end_controls_section();
        $this->style_controls();
    }

    protected function render() {
        $s = $this->get_settings_for_display();
        echo MCERB_Events_Front::next_event(['label' => $s['label'], 'category' => $s['category'], 'count' => $s['count'] ?? 1]); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside
    }
}

class MCERB_Widget_Events extends MCERB_Widget_Event_Base {
    public function get_name() {
        return 'mcerb-events-list';
    }

    public function get_title() {
        return __('Events list', 'mcerb');
    }

    protected function register_controls() {
        $this->start_controls_section('content', ['label' => __('Events list', 'mcerb')]);
        $this->category_control();
        $this->add_control('filters', ['label' => __('Show category filters', 'mcerb'), 'type' => \Elementor\Controls_Manager::SWITCHER, 'return_value' => 'yes', 'default' => 'yes']);
        $this->add_control('limit', ['label' => __('How many Events (0: all)', 'mcerb'), 'type' => \Elementor\Controls_Manager::NUMBER, 'min' => 0, 'default' => 0]);
        $this->add_control('ended', ['label' => __('Show ended events', 'mcerb'), 'type' => \Elementor\Controls_Manager::SWITCHER, 'return_value' => 'yes', 'default' => 'yes', 'description' => __('After the upcoming ones, marked Ended. Tickets stay closed.', 'mcerb')]);
        $this->end_controls_section();
        $this->style_controls();
    }

    protected function render() {
        $s = $this->get_settings_for_display();
        echo MCERB_Events_Front::events(['category' => $s['category'], 'filters' => $s['filters'] === 'yes' ? 'yes' : 'no', 'limit' => (int) $s['limit'], 'ended' => ($s['ended'] ?? 'yes') === 'yes' ? 'yes' : 'no']); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside
    }
}

class MCERB_Widget_Tickets extends MCERB_Widget_Event_Base {
    public function get_name() {
        return 'mcerb-event-tickets';
    }

    public function get_title() {
        return __('Event tickets', 'mcerb');
    }

    protected function register_controls() {
        $this->start_controls_section('content', ['label' => __('Event tickets', 'mcerb')]);
        $this->add_control('note', ['type' => \Elementor\Controls_Manager::RAW_HTML,
            'raw' => esc_html__('Shows the Event named in the link (?event=). Set this page as the Event page in Bookings > Settings.', 'mcerb')]);
        $this->end_controls_section();
        $this->style_controls();
    }

    protected function render() {
        echo MCERB_Events_Front::tickets(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside
    }
}
