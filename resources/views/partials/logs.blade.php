@php
    $is_archived = $is_archived ?? false;
    $id_prefix = $id_prefix ?? '';
    $model = $model ?? null;
    $subject_id = $subject_id ?? null;
@endphp

@if(!$is_archived)
<div class="modal-content">
    <div class="modal-header">
        <h5 class="modal-title" id="AjaxModalLabel">Logs</h5>
        <button type="button" class="btn-close" data-dismiss="modal" aria-label="Close"></button>
    </div>
    <div class="modal-body">
        <div id="current-logs">
@endif

            @if($is_archived)
                <h5 class="mt-3 mb-3">{{ __('cruds.auditLog.archived') }}</h5>
            @endif

            @forelse($logs as $key => $log)
                @php
                    $user = \App\Models\User::withTrashed()->find($log->user_id);
                    $collapseId = $id_prefix . $log->id;
                    $properties = $log->properties;
                    if ($properties instanceof \Illuminate\Support\Collection) {
                        $properties = $properties->toArray();
                    } elseif (is_string($properties)) {
                        $properties = json_decode($properties, true) ?: [];
                    } elseif (!is_array($properties)) {
                        $properties = [];
                    }
                @endphp
                @if(!empty($properties))
                    <div class="card">
                        <div class="card-header" id="heading{{ $collapseId }}">
                            <h2 class="mb-0">
                                <button class="btn btn-default" type="button" data-toggle="collapse" data-target="#collapse{{ $collapseId }}" aria-expanded="false" aria-controls="collapse{{ $collapseId }}">
                                    <span>{{ $user ? $user->name : '' }}</span> - <span style="color:rebeccapurple"> {{ $log->created_at }} </span>
                                </button>
                            </h2>
                        </div>
                        <div id="collapse{{ $collapseId }}" class="collapse" aria-labelledby="heading{{ $collapseId }}">
                            <div class="card-body" style="direction: rtl;background: #f1f1f1;  padding: 20px; border-radius: 40px;">
                                <h5>
                                    <span class="badge badge-warning text-dark">{{ str_replace('App\Models\\','',$log->subject_type) }}</span>
                                    <span class="badge badge-danger">{{ $log->description }}</span>
                                </h5>
                                <div class="row">
                                    @foreach($properties as $propKey => $value)
                                        <div class="col-md-4 mb-2">
                                            @if(!is_array($value))
                                                <span class="badge badge-info">{{ __('cruds.'.$crud_name.'.fields.'.$propKey) }}</span>
                                                {{ $value }}
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    </div>
                @endif
            @empty
                @if($is_archived)
                    <p class="text-muted">{{ __('cruds.auditLog.no_archived_logs') }}</p>
                @endif
            @endforelse

@if(!$is_archived)
        </div>
        <div id="archived-logs"></div>
        @if($model && $subject_id)
            <div class="mt-3 text-center" id="load-archived-logs-wrap">
                <button type="button"
                        class="btn btn-outline-secondary"
                        id="load-archived-logs-btn"
                        data-model="{{ $model }}"
                        data-subject-id="{{ $subject_id }}"
                        data-crud-name="{{ $crud_name }}">
                    {{ __('cruds.auditLog.load_archived') }}
                </button>
            </div>
        @endif
    </div>
</div>
@endif
