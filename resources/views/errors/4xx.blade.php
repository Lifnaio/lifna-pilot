<x-error-page :code="$exception->getStatusCode()" icon="lucide:circle-alert" title="That can't be done right now"
    description="It may already have been done, perhaps in another tab or by someone on your team. Go back, reload the page and look at where things stand." />
