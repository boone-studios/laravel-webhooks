# Webhook Delivery Failed Permanently

A webhook delivery to **{{ $log->url }}** for event `{{ $log->event }}` has permanently failed after exhausting retries.

@if(!empty($log->response))
```
{{ $log->response }}
```
@endif

Please check your endpoint and replay the delivery from your dashboard when ready.
