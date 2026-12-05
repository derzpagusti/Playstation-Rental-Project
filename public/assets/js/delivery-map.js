
/*
 * NovaPS - Delivery Location Map
 * Leaflet 1.9.4 + OpenStreetMap
 *
 * Coordinates are saved only during checkout.
 * No reverse geocoding is performed.
 */

(() => {
    "use strict";

    const mapElement =
        document.getElementById("delivery-map");

    const locateButton =
        document.getElementById("use-current-location");

    const clearButton =
        document.getElementById("clear-delivery-pin");

    const latitudeInput =
        document.getElementById("delivery-latitude");

    const longitudeInput =
        document.getElementById("delivery-longitude");

    const statusElement =
        document.getElementById("delivery-location-status");

    const coordinatesElement =
        document.getElementById("delivery-coordinates");

    if (!mapElement) return;

    const fields = [
        locateButton,
        clearButton,
        latitudeInput,
        longitudeInput,
        statusElement,
        coordinatesElement
    ];

    if (
        typeof L === "undefined" ||
        fields.some(field => !field)
    ) {
        console.error(
            "Leaflet or delivery map elements are unavailable."
        );

        if (statusElement) {
            statusElement.textContent =
                "Unable to load the map. Please refresh the page.";
        }

        if (locateButton) {
            locateButton.disabled = true;
        }

        if (clearButton) {
            clearButton.disabled = true;
        }

        return;
    }


    /* =========================================
       Map Initialization
       ========================================= */

    // Initial map center, not a delivery location.
    const MALANG_CENTER = [-7.9666, 112.6326];

    const map = L.map(mapElement).setView(
        MALANG_CENTER,
        13
    );

    L.tileLayer(
        "https://tile.openstreetmap.org/{z}/{x}/{y}.png",
        {
            maxZoom: 19,

            attribution:
                '&copy; <a href="https://www.openstreetmap.org/copyright">' +
                'OpenStreetMap contributors</a>'
        }
    ).addTo(map);

    let marker = null;

    // Prevent outdated geolocation results
    // from replacing a manually selected pin.
    let locationRequest = 0;


    /* =========================================
       Location Button
       ========================================= */

    const locateIcon = locateButton.querySelector("svg");

    const locateLabel = document.createElement("span");

    locateLabel.textContent = "Use My Location";

    if (locateIcon) {
        locateButton.replaceChildren(
            locateIcon,
            locateLabel
        );
    } else {
        locateButton.replaceChildren(locateLabel);
    }

    function setLocating(isLocating) {
        locateButton.disabled = isLocating;

        locateButton.setAttribute(
            "aria-busy",
            String(isLocating)
        );

        locateLabel.textContent = isLocating
            ? "Locating..."
            : "Use My Location";
    }

    function cancelLocationRequest() {
        locationRequest++;

        setLocating(false);
    }


    /* =========================================
       Status and Form Synchronization
       ========================================= */

    function setStatus(message) {
        statusElement.textContent = message;
    }

    function notifyLocationChange() {
        latitudeInput.dispatchEvent(
            new Event("change", {
                bubbles: true
            })
        );

        longitudeInput.dispatchEvent(
            new Event("change", {
                bubbles: true
            })
        );
    }


    /* =========================================
       Set Delivery Pin
       ========================================= */

    function setPin(lat, lng, zoom = false) {
        const latitude = Number(lat);
        const longitude = Number(lng);

        const valid =
            Number.isFinite(latitude) &&
            Number.isFinite(longitude) &&
            latitude >= -90 &&
            latitude <= 90 &&
            longitude >= -180 &&
            longitude <= 180;

        if (!valid) {
            setStatus(
                "Invalid coordinates. Please select another location."
            );

            return false;
        }

        const position = [
            latitude,
            longitude
        ];

        if (!marker) {
            marker = L.marker(position, {
                draggable: true
            }).addTo(map);

            marker.on("dragstart", () => {
                cancelLocationRequest();
            });

            marker.on("dragend", () => {
                cancelLocationRequest();

                const point = marker.getLatLng();

                setPin(
                    point.lat,
                    point.lng
                );
            });

        } else {
            marker.setLatLng(position);
        }

        latitudeInput.value =
            latitude.toFixed(7);

        longitudeInput.value =
            longitude.toFixed(7);

        coordinatesElement.textContent =
            `Latitude: ${latitudeInput.value} | ` +
            `Longitude: ${longitudeInput.value}`;

        setStatus(
            "Make sure the pin matches your delivery destination."
        );

        if (zoom) {
            map.setView(position, 17);
        }

        notifyLocationChange();

        return true;
    }


    /* =========================================
       Manual Location Selection
       ========================================= */

    map.on("click", event => {
        cancelLocationRequest();

        setPin(
            event.latlng.lat,
            event.latlng.lng
        );
    });


    /* =========================================
       Browser Geolocation
       ========================================= */

    locateButton.addEventListener("click", () => {

        if (!navigator.geolocation) {
            setStatus(
                "Your browser does not support location access. " +
                "Please select your location manually."
            );

            return;
        }

        if (!window.isSecureContext) {
            setStatus(
                "Location access requires a secure connection. " +
                "Please select your location manually."
            );

            return;
        }

        const requestId = ++locationRequest;

        setLocating(true);

        setStatus(
            "Finding your current location..."
        );

        try {
            navigator.geolocation.getCurrentPosition(

                // Success
                position => {
                    if (
                        requestId !== locationRequest
                    ) {
                        return;
                    }

                    setLocating(false);

                    setPin(
                        position.coords.latitude,
                        position.coords.longitude,
                        true
                    );
                },

                // Error
                error => {
                    if (
                        requestId !== locationRequest
                    ) {
                        return;
                    }

                    setLocating(false);

                    const messages = {

                        1:
                            "Location permission was denied. " +
                            "Please select your location manually.",

                        2:
                            "Your current location is unavailable. " +
                            "Please select a location on the map.",

                        3:
                            "Location request timed out. " +
                            "Try again or select your location manually."
                    };

                    setStatus(
                        messages[error.code] ||
                        "Unable to determine your current location."
                    );
                },

                {
                    enableHighAccuracy: true,
                    timeout: 15000,
                    maximumAge: 0
                }
            );

        } catch (error) {
            if (requestId !== locationRequest) {
                return;
            }

            setLocating(false);

            setStatus(
                "Unable to access your location. " +
                "Please select it manually on the map."
            );

            console.error(
                "Geolocation error:",
                error
            );
        }

    });


    /* =========================================
       Clear Delivery Pin
       ========================================= */

    clearButton.addEventListener("click", () => {
        cancelLocationRequest();

        if (marker) {
            map.removeLayer(marker);

            marker = null;
        }

        latitudeInput.value = "";
        longitudeInput.value = "";

        coordinatesElement.textContent = "";

        setStatus(
            "Select your delivery destination on the map."
        );

        notifyLocationChange();
    });


    /* =========================================
       Final Initialization
       ========================================= */

    clearButton.disabled = true;

    window.addEventListener("load", () => {
        map.invalidateSize();
    });

})();
