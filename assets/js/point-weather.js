(() => {
    const settings = JSON.parse(document.querySelector('#weather-settings').textContent);
    const opening = settings.boundary.properties.opening_view;
    const status = document.querySelector('#point-status');
    const print = document.querySelector('#weather-print');
    const fields = print.form.elements;
    const body = document.querySelector('#weather-rows');
    const historyPanel = document.querySelector('#weather-history');
    const readings = document.querySelector('#weather-readings');
    const nextHoursBody = document.querySelector('#weather-next-hours');
    const places = JSON.parse(document.querySelector('[data-map-place-labels]').textContent);
    let map, pin, selection, request, timer;
    const entries = [];

    function placeAt(lat, lng) {
        const point = L.latLng(lat, lng);
        const nearby = [...places.landmarks, ...places.barangays]
            .map(place => ({name: place.name, distance: point.distanceTo([place.lat, place.lng])}))
            .sort((a, b) => a.distance - b.distance)[0];
        if (!nearby) return 'Selected location in Atok';
        const distance = nearby.distance < 1000
            ? Math.round(nearby.distance) + ' m'
            : (nearby.distance / 1000).toFixed(1) + ' km';
        return distance + ' from ' + nearby.name + ', Atok';
    }

    function row(values, heading) {
        const tr = document.createElement('tr');
        for (const value of values) {
            const cell = document.createElement(heading ? 'th' : 'td');
            cell.textContent = value;
            tr.append(cell);
        }
        return tr;
    }

    function display(value, unit = '') {
        return typeof value === 'number' && Number.isFinite(value)
            ? Number(value.toFixed(1)).toString() + unit
            : 'Unavailable';
    }

    function updateReadings(data) {
        document.querySelector('#weather-estimate-time').textContent = data.estimate_time;
        document.querySelector('#weather-checked-time').textContent = data.checked;
        document.querySelector('#weather-source-time').textContent = data.source_checked;
        const current = data.current;
        const formatted = {
            condition: current.condition || 'Unavailable',
            temperature: display(current.temperature, ' °C'),
            precipitation_probability: display(current.precipitation_probability, '%'),
            precipitation: display(current.precipitation, ' mm'),
            humidity: display(current.humidity, '%'),
            wind_speed: display(current.wind_speed, ' km/h'),
            wind_gust: display(current.wind_gust, ' km/h'),
            wind_direction: current.wind_direction || 'Unavailable'
        };
        for (const [name, value] of Object.entries(formatted)) {
            document.querySelector(`[data-reading="${name}"]`).textContent = value;
        }
        for (const [name, value] of Object.entries(data.accumulations)) {
            document.querySelector(`[data-rain-total="${name}"]`).textContent = display(value, ' mm');
        }
        nextHoursBody.replaceChildren();
        for (const hour of data.next_hours) {
            const time = hour.time.includes(' ') ? hour.time.split(' ')[1] : hour.time;
            nextHoursBody.append(row([
                time,
                display(hour.probability, '%'),
                display(hour.precipitation, ' mm')
            ], false));
        }
        if (!data.next_hours.length) {
            nextHoursBody.append(row(['Unavailable', 'Unavailable', 'Unavailable'], false));
        }
        readings.hidden = false;
        historyPanel.hidden = false;
    }

    async function refresh() {
        if (!selection || request) return;
        const current = new AbortController();
        request = current;
        try {
            const query = new URLSearchParams(selection);
            const response = await fetch('point-weather.php?' + query, {
                signal: current.signal,
                headers: {Accept: 'application/json'},
                cache: 'no-store'
            });
            const result = await response.json();
            if (current !== request) return;
            if (!response.ok) throw new Error(result.error || 'Weather estimates are temporarily unavailable.');
            const data = JSON.parse(result.snapshot);
            document.querySelector('#weather-columns').replaceChildren(row(data.headers, true));
            entries.unshift(result);
            if (entries.length > 5) entries.pop();
            body.replaceChildren(...entries.map(entry => row(JSON.parse(entry.snapshot).row, false)));
            fields.snapshot.value = JSON.stringify(entries);
            fields.delayed.value = '0';
            print.disabled = false;
            updateReadings(data);
            status.textContent = 'Weather estimate refreshed. The estimate time and source fetch time are shown separately.';
        } catch (error) {
            if (current !== request || current.signal.aborted) return;
            fields.delayed.value = '1';
            status.textContent = print.disabled
                ? (error.message || 'Weather unavailable. Retrying in five seconds.')
                : 'Update unavailable. Showing the last successful estimates. ' + (error.message || '');
        } finally {
            if (request === current) request = null;
        }
    }

    function select(lat, lng, place) {
        reset();
        selection = {lat: lat.toFixed(5), lng: lng.toFixed(5), place};
        document.querySelector('#weather-place').textContent = place;
        status.textContent = 'Checking the selected location…';
        if (map) {
            pin = L.marker([lat, lng], {title: place}).addTo(map);
            map.panTo([lat, lng]);
        }
        refresh();
        timer = setInterval(refresh, 5000);
    }

    function reset() {
        clearInterval(timer);
        entries.length = 0;
        request?.abort();
        request = null;
        selection = null;
        pin?.remove();
        pin = null;
        readings.hidden = true;
        historyPanel.hidden = true;
        print.disabled = true;
        fields.snapshot.value = '';
        body.replaceChildren();
        nextHoursBody.replaceChildren();
        status.textContent = 'Weather readings appear here after you select a map point.';
        document.querySelector('#weather-place').textContent = 'Select a location';
    }

    if (window.L) {
        map = L.map('community-map').setView(opening, 14);
        drawAtok(map, settings.boundary, document.querySelector('#show-atok'));
        addCartoTiles(map, settings.key, () => {
            document.querySelector('#tile-message').textContent = 'Map tiles unavailable. You can still search for a place.';
        });
        setupPlaceSearch(map, settings.boundary, document.querySelector('[data-place-search]'), (lat, lng, place) => {
            map.setView([lat, lng], 16);
            select(lat, lng, place);
        }, reset);
        map.on('click', event => {
            const {lat, lng} = event.latlng;
            if (insideAtok(lat, lng, settings.boundary)) select(lat, lng, placeAt(lat, lng));
            else status.textContent = 'Choose a point inside Atok. The previous location is still selected.';
        });
    }
    reset();
    window.addEventListener('pagehide', reset);
})();
