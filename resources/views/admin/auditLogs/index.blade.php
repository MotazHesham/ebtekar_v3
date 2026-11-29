@extends('layouts.admin')
@section('content')

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span>{{ __('cruds.auditLog.title_singular') }} {{ __('global.list') }}</span>
        <a class="btn btn-sm btn-secondary" href="{{ route('admin.audit-logs.archive') }}">
            {{ __('cruds.auditLog.archive_history') }}
        </a>
    </div>

    <div class="card-body">
        <table class=" table table-bordered table-striped table-hover ajaxTable datatable datatable-AuditLog">
            <thead>
                <tr>
                    <th width="10">

                    </th>
                    <th>
                        {{ __('cruds.auditLog.fields.id') }}
                    </th>
                    <th>
                        {{ __('cruds.auditLog.fields.description') }}
                    </th>
                    <th>
                        {{ __('cruds.auditLog.fields.subject_id') }}
                    </th>
                    <th>
                        {{ __('cruds.auditLog.fields.subject_type') }}
                    </th>
                    <th>
                        {{ __('cruds.auditLog.fields.user_id') }}
                    </th>
                    <th>
                        {{ __('cruds.auditLog.fields.host') }}
                    </th>
                    <th>
                        {{ __('cruds.auditLog.fields.created_at') }}
                    </th>
                    <th>
                        &nbsp;
                    </th>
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
    ajax: "{{ route('admin.audit-logs.index') }}",
    columns: [
      { data: 'placeholder', name: 'placeholder' },
{ data: 'id', name: 'id' },
{ data: 'description', name: 'description' },
{ data: 'subject_id', name: 'subject_id' },
{ data: 'subject_type', name: 'subject_type' },
{ data: 'user_id', name: 'user_id' },
{ data: 'host', name: 'host' },
{ data: 'created_at', name: 'created_at' },
{ data: 'actions', name: '{{ __('global.actions') }}' }
    ],
    orderCellsTop: true,
    order: [[ 1, 'desc' ]],
    pageLength: 100,
  };
  let table = $('.datatable-AuditLog').DataTable(dtOverrideGlobals);
  $('a[data-toggle="tab"]').on('shown.bs.tab click', function(e){
      $($.fn.dataTable.tables(true)).DataTable()
          .columns.adjust();
  });
  
});

</script>
@endsection
