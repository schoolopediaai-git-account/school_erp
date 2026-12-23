{{--
    The words our JavaScript says on its own, through __() like every other
    string, so Settings -> Content and the pencil reword them too.

    Key = the English source string (what the script asks for), value = the
    school's wording. resources/js/words.js reads this; a page without it
    falls back to the English key. Most scripts get their words from the
    component that starts them (x-form.date, x-busy-overlay, x-confirm-dialog);
    these are the words a script needs when nobody handed it any.
--}}
<script type="application/json" id="ui-script-words">{!! json_encode([
    'Select' => __('Select'),
    'AM' => __('AM'),
    'PM' => __('PM'),
    'Step :step of :count' => __('Step :step of :count'),
    'Finishing…' => __('Finishing…'),
    'Sunday' => __('Sunday'),
    'Mo' => __('Mo'), 'Tu' => __('Tu'), 'We' => __('We'), 'Th' => __('Th'), 'Fr' => __('Fr'), 'Sa' => __('Sa'), 'Su' => __('Su'),
    'January' => __('January'), 'February' => __('February'), 'March' => __('March'), 'April' => __('April'),
    'May' => __('May'), 'June' => __('June'), 'July' => __('July'), 'August' => __('August'),
    'September' => __('September'), 'October' => __('October'), 'November' => __('November'), 'December' => __('December'),
    'Enter the date as dd/mm/yyyy.' => __('Enter the date as dd/mm/yyyy.'),
    'Cannot be earlier than :date.' => __('Cannot be earlier than :date.'),
    'Cannot be later than :date.' => __('Cannot be later than :date.'),
    'This date cannot be in the future.' => __('This date cannot be in the future.'),
    'of :count' => __('of :count'),
    'This file is too big' => __('This file is too big'),
    ':name is :size. The limit is :max.' => __(':name is :size. The limit is :max.'),
    'OK' => __('OK'),
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
