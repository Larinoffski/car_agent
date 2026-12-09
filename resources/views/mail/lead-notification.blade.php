New request #{{ $lead->id }} for your listing

Listing: {{ $listing->title }} (#{{ $listing->id }})

From: {{ $lead->contact_name }}
Email: {{ $lead->email }}
@if ($lead->phone !== null)
Phone: {{ $lead->phone }}
@endif
@if ($lead->message !== null)

Message:
{{ $lead->message }}
@endif
