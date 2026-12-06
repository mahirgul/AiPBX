/**
 * Universal Dynamic PBX Destination Helper
 */
// The portal can reload this page script when navigating between views.
var destinationRequests = new WeakMap();

function loadDestinationOptions(typeSelectId, idSelectId, selectedValue = '') {
    const typeEl = document.getElementById(typeSelectId);
    const idEl = document.getElementById(idSelectId);
    if (!typeEl || !idEl) return;

    destinationRequests.get(idEl)?.abort();
    const moduleKey = typeEl.value;
    if (!moduleKey) {
        destinationRequests.delete(idEl);
        idEl.replaceChildren(new Option(__('js.common.no_destination_dash'), ''));
        return;
    }

    const request = new AbortController();
    destinationRequests.set(idEl, request);
    idEl.replaceChildren(new Option(__('js.common.loading'), ''));
    const params = new URLSearchParams({module: moduleKey});
    // Only the inbound DID selector offers "extension = DID".
    if (typeEl.dataset.destContext) params.set('context', typeEl.dataset.destContext);

    return fetch('/api/destinations.php?' + params, {signal: request.signal})
        .then(response => response.json())
        .then(data => {
            if (destinationRequests.get(idEl) !== request) return;
            if (!data.success || !Array.isArray(data.options)) {
                idEl.replaceChildren(new Option(__('js.common.load_error'), ''));
            } else if (data.options.length === 0) {
                idEl.replaceChildren(new Option(__('js.common.no_options'), ''));
            } else {
                idEl.replaceChildren(...data.options.map(item =>
                    new Option(item.name, item.id, false, String(item.id) === String(selectedValue))
                ));
            }
        })
        .catch(err => {
            if (destinationRequests.get(idEl) !== request || request.signal.aborted) return;
            console.error('Destination load error:', err);
            idEl.replaceChildren(new Option(__('js.common.connection_error'), ''));
        })
        .finally(() => {
            if (destinationRequests.get(idEl) === request) destinationRequests.delete(idEl);
        });
}

/** Fill the type and reload the target when opening an editor or adding a row. */
function setDestinationSelection(typeSelectId, idSelectId, moduleKey, selectedValue = '') {
    const typeEl = document.getElementById(typeSelectId);
    if (!typeEl) return;
    typeEl.value = moduleKey;
    bindDestinationSelector(typeSelectId, idSelectId);
    return loadDestinationOptions(typeSelectId, idSelectId, selectedValue);
}

function bindDestinationSelector(typeSelectId, idSelectId) {
    const typeEl = document.getElementById(typeSelectId);
    if (typeEl) {
        if (typeEl.dataset.destinationBound === 'true') return;
        typeEl.dataset.destinationBound = 'true';
        typeEl.addEventListener('change', function() {
            loadDestinationOptions(typeSelectId, idSelectId);
        });
    }
}

/**
 * A type select with data-dest-target="<id select>" (and data-dest-selected)
 * needs no script of its own: it is bound and filled when the page loads.
 */
function initDestinationPairs(root = document) {
    root.querySelectorAll('select[data-dest-target]').forEach(function (typeEl) {
        bindDestinationSelector(typeEl.id, typeEl.dataset.destTarget);
        loadDestinationOptions(typeEl.id, typeEl.dataset.destTarget, typeEl.dataset.destSelected || '');
    });
}
initDestinationPairs();
