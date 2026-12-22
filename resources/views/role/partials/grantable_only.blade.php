{{-- A user who is not the admin may give only permissions they hold (the server refuses the rest):
     leave out the others, and a group with none left. $grantable is null for the admin. --}}
@if(!is_null($grantable ?? null))
<script>
document.addEventListener('DOMContentLoaded', function () {
    var grantable = @json(array_values($grantable));
    var form = document.querySelector('form#role_form, form#role_add_form');
    if (!form) { return; }
    form.querySelectorAll('input[name="permissions[]"], input[name^="radio_option["], input[name="spg_permissions[]"]').forEach(function (input) {
        if (input.value === '' || input.value === 'none' || grantable.indexOf(input.value) !== -1) { return; }
        var holder = input.closest('.col-md-12') || input.closest('.checkbox') || input.closest('.radio');
        (holder || input).remove();
    });
    // a group, or a heading row (price groups), with nothing left to tick
    form.querySelectorAll('.check_group, .row').forEach(function (group) {
        if (!group.classList.contains('check_group') && (!group.querySelector(':scope > [class*="col-md-"] > h4') || group.querySelector('input, select, textarea'))) { return; }
        if (!group.querySelector('input[name="permissions[]"], input[name^="radio_option["], input[name="spg_permissions[]"]')) {
            var next = group.nextElementSibling;
            if (next && next.tagName === 'HR') { next.remove(); }
            group.remove();
        }
    });
});
</script>
@endif
