{{--
    One in/out time on a staff row, picked on a clock that opens on the
    current time. Needs $id, $field (check_in / check_out), $label, $readOnly
    and an attendanceGrid() scope.
--}}
@include('livewire.attendance.partials.clock-field', [
    'read' => "notes[{$id}].{$field}",
    'write' => "notes[{$id}].{$field} = v",
    'label' => $label,
])
