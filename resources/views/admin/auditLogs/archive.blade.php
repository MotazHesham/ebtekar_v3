@extends('layouts.admin')
@section('content')

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span>{{ __('cruds.auditLog.archive_history') }}</span>
        <a class="btn btn-sm btn-default" href="{{ route('admin.audit-logs.index') }}">
            {{ __('global.back_to_list') }}
        </a>
    </div>

    <div class="card-body">
        <table class="table table-bordered table-striped table-hover ajaxTable datatable datatable-AuditLogArchive">
            <thead>
                <tr>
                    <th width="10"></th>
                    <th>{{ __('cruds.auditLog.fields.id') }}</th>
                    <th>{{ __('cruds.auditLog.fields.original_id') }}</th>
                    <th>{{ __('cruds.auditLog.fields.description') }}</th>
                    <th>{{ __('cruds.auditLog.fields.subject_id') }}</th>
                    <th>{{ __('cruds.auditLog.fields.subject_type') }}</th>
                    <th>{{ __('cruds.auditLog.fields.user_id') }}</th>
                    <th>{{ __('cruds.auditLog.fields.host') }}</th>
                    <th>{{ __('cruds.auditLog.fields.created_at') }}</th>
                    <th>{{ __('cruds.auditLog.fields.archived_at') }}</th>
                    <th>&nbsp;</th>
                </tr>
            </thead>
        </table>
    </div>
</div>

@endsection
@section('scripts')
@parent
<script>
$(function () {
  let dtButtons = $.extend(true, [], $.fn.dataTable.defaults.buttons)

  let dtOverrideGlobals = {
    buttons: dtButtons,
    processing: true,
    serverSide: true,
    retrieve: true,
    aaSorting: [],
    ajax: "{{ route('admin.audit-logs.archive') }}",
    columns: [
      { data: 'placeholder', name: 'placeholder' },
      { data: 'id', name: 'id' },
      { data: 'original_id', name: 'original_id' },
      { data: 'description', name: 'description' },
      { data: 'subject_id', name: 'subject_id' },
      { data: 'subject_type', name: 'subject_type' },
      { data: 'user_id', name: 'user_id' },
      { data: 'host', name: 'host' },
      { data: 'created_at', name: 'created_at' },
      { data: 'archived_at', name: 'archived_at' },
      { data: 'actions', name: '{{ __('global.actions') }}' }
    ],
    orderCellsTop: true,
    order: [[ 1, 'desc' ]],
    pageLength: 100,
  };
  $('.datatable-AuditLogArchive').DataTable(dtOverrideGlobals);
});
</script>
@endsection
