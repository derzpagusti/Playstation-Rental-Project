/**
 * NovaPS - Delivery Location Map (delivery-map.js)
 *
 * Peta interaktif untuk memilih lokasi pengiriman menggunakan Leaflet + OpenStreetMap.
 * Fitur: klik peta untuk set pin, geolocation browser (GPS), reverse geocoding (Geoapify),
 * perhitungan ongkir Haversine dengan koreksi faktor jarak, real-time shipping quote.
 * Event custom "novaps:delivery-quote" untuk sinkronisasi ke order-form.js.
 *
 * @module customer/delivery-map
 * @version 1.0.0
 * @requires Leaflet (L) - loaded via CDN di HTML
 * @requires Geoapify API - via backend proxy /api/delivery/reverse-geocode.php
 * @requires NovaPS namespace (session.js - auth check via data-require-login di HTML)
 *
 * ============================================================
 * DEPENDENSI EKSTERNAL
 * ============================================================
 * - Leaflet JS & CSS: https://unpkg.com/leaflet@1.9.4/
 * - OpenStreetMap tiles: https://tile.openstreetmap.org/
 * - Geoapify Reverse Geocoding: via backend proxy
 *
 * ============================================================
 * DOM ELEMENTS (wajib ada di HTML)
 * ============================================================
 * - #delivery-map: container peta (div, height via CSS)
 * - #use-current-location: button geolocation
 * - #clear-delivery-pin: button hapus pin
 * - #delivery-latitude: hidden input latitude
 * - #delivery-longitude: hidden input longitude
 * - #delivery-location-status: teks status/instruksi
 * - #delivery-coordinates: tampilan koordinat
 * - #address: textarea alamat (bisa edit manual)
 * - #delivery-address-hint: hint alamat
 * - #delivery-quote-state: status quote ongkir
 * - #delivery-distance: jarak (km)
 * - #delivery-duration: estimasi waktu (menit)
 * - #delivery-shipping-cost: biaya ongkir (Rp)
 * - #delivery-rate: rate per km & pembulatan
 * - #delivery-estimate-hint: detail perhitungan
 * - #retry-delivery-quote: button retry quote
 *
 * ============================================================
 * KOORDINAT & KONSTANTA
 * ============================================================
 * - MALANG_CENTER: [-7.9666, 112.6326] (pusat peta default, Kota Malang)
 * - Zoom default: 13
 * - Tile layer: OpenStreetMap (maxZoom 19)
 * - Attribution: OSM contributors + Geoapify
 *
 * ============================================================
 * STATE MANAGEMENT
 * ============================================================
 * - map: L.Map instance
 * - marker: L.Marker (pin pelanggan, draggable)
 * - storeMarker: L.CircleMarker (lokasi toko NovaPS)
 * - distanceLine: L.Polyline (garis toko-pelanggan)
 * - locationRequest: number (counter untuk cancel geolocation stale)
 * - deliveryRequest: number (counter untuk cancel delivery quote stale)
 * - addressRevision: number (counter untuk detect manual address edit)
 * - lookupTimer: number|null (debounce timeout)
 * - quoteController: AbortController|null (fetch quote)
 * - addressController: AbortController|null (fetch reverse geocode)
 * - rupiah: Intl.NumberFormat untuk format Rupiah
 *
 * ============================================================
 * PENGELOLAAN REQUEST STALE (Race Condition Prevention)
 * ============================================================
 * Setiap async operation pakai requestId counter:
 * - locationRequest: geolocation browser
 * - deliveryRequest: shipping quote & reverse geocode
 * - addressRevision: address input manual
 * Saat response kembali, cek requestId === currentCounter
 * Jika tidak match: response dibuang (stale)
 *
 * ============================================================
 * SET PIN (setPin)
 * ============================================================
 * @param {number} lat - Latitude
 * @param {number} lng - Longitude
 * @param {boolean} zoom - Apakah zoom ke lokasi
 * @returns {boolean} True jika valid & pin diset
 *
 * Validasi: finite, lat -90 to 90, lng -180 to 180
 * Buat marker baru (draggable) atau update existing
 * Event marker:
 *   - dragstart: cancel location/delivery requests, reset quote, clear inputs
 *   - dragend: setPin dengan posisi baru
 * Update hidden inputs (7 decimal places), coordinates display
 * Trigger scheduleDeliveryLookup() (debounced 400ms)
 * Dispatch change event pada latitude/longitude inputs
 *
 * ============================================================
 * MANUAL LOCATION SELECTION (Map Click)
 * ============================================================
 * map.on("click") -> cancelLocationRequest() -> setPin(latlng)
 * User klik peta = pilih lokasi manual
 *
 * ============================================================
 * BROWSER GEOLOCATION (GPS)
 * ============================================================
 * Button #use-current-location click:
 *   - Cek navigator.geolocation & window.isSecureContext (HTTPS/localhost)
 *   - locationRequest++ (counter)
 *   - setLocating(true): disable button, aria-busy, label "Locating..."
 *   - navigator.geolocation.getCurrentPosition(
 *       success: setPin(lat, lng, true) dengan zoom
 *       error: tampilkan pesan sesuai error.code (1=denied, 2=unavailable, 3=timeout)
 *       options: enableHighAccuracy, timeout 15s, maximumAge 0
 *     )
 *   - Catch error: setLocating(false), tampilkan error
 *
 * ============================================================
 * CLEAR PIN
 * ============================================================
 * Button #clear-delivery-pin click:
 *   - cancelLocationRequest(), cancelDeliveryRequests()
 *   - resetDeliveryQuote()
 *   - Hapus marker dari map
 *   - Clear hidden inputs & coordinates display
 *   - Dispatch change event
 *
 * ============================================================
 * DELIVERY QUOTE & ADDRESS LOOKUP
 * ============================================================
 * scheduleDeliveryLookup() (dipanggil setelah setPin, debounced 400ms):
 *   - cancelDeliveryRequests() (abort pending, increment counter)
 *   - resetDeliveryQuote("Calculating...")
 *   - Koordinat dari hidden inputs
 *   - loadDeliveryQuote() -> POST /api/delivery/quote.php
 *   - loadDeliveryAddress() -> POST /api/delivery/reverse-geocode.php
 *
 * requestDelivery(endpoint, coordinates, signal):
 *   - Fetch ke /api/delivery/{endpoint}.php (POST, JSON, credentials same-origin)
 *   - Timeout: quote 10s, address 12s (via AbortController)
 *   - Validasi response.ok & result.success === true
 *   - Return result.data
 *
 * publishQuote(quote):
 *   - Dispatch CustomEvent "novaps:delivery-quote" {detail: {quote}}
 *   - Digunakan order-form.js untuk update summary biaya
 *
 * renderDeliveryQuote(quote):
 *   - Update DOM: distance, duration, shipping cost, rate, hint
 *   - Buat/update storeMarker (circle biru, tooltip "NovaPS")
 *   - Buat distanceLine (polyline putus-putus ungu)
 *   - publishQuote(quote)
 *
 * resetDeliveryQuote(message):
 *   - Hapus distanceLine
 *   - Reset DOM ke default (—)
 *   - quoteState = message
 *   - Tampilkan retry button jika error
 *   - publishQuote(null)
 *
 * retryQuoteButton:
 *   - Hanya retry shipping quote (tidak reverse geocode)
 *   - Abort quoteController lama
 *   - loadDeliveryQuote dengan deliveryRequest current
 *
 * ============================================================
 * REVERSE GEOCODING (Address Detection)
 * ============================================================
 * loadDeliveryAddress(coordinates, requestId, revision):
 *   - Fetch reverse-geocode
 *   - Cek requestId & addressRevision (jika user edit manual, jangan overwrite)
 *   - Sukses: addressInput.value = result.address, dispatch input event
 *   - Hint: "Alamat terdeteksi dari lokasi Anda. Anda bisa mengeditnya."
 *   - Error: "Tidak dapat mendeteksi alamat. Silakan masukkan manual."
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side auth)
 * - Semua API: credentials: "same-origin" (PHPSESSID cookie)
 * - Server-side validasi: user hanya akses delivery sendiri
 * - Server-side perhitungan ongkir (Haversine + koreksi)
 * - Rate limiting di server (Geoapify & quote)
 * - HTTPS required untuk geolocation (isSecureContext)
 * - Validasi koordinat di client & server
 */

(() => {
    "use strict";

    // ============================================================
    // DOM ELEMENTS & GUARD
    // ============================================================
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

    const addressInput =
        document.getElementById("address");

    const addressHint =
        document.getElementById("delivery-address-hint");

    const quoteState =
        document.getElementById("delivery-quote-state");

    const distanceElement =
        document.getElementById("delivery-distance");

    const durationElement =
        document.getElementById("delivery-duration");

    const shippingElement =
        document.getElementById("delivery-shipping-cost");

    const rateElement =
        document.getElementById("delivery-rate");

    const estimateHint =
        document.getElementById("delivery-estimate-hint");

    const retryQuoteButton =
        document.getElementById("retry-delivery-quote");

    // Guard: elemen wajib ada
    if (!mapElement) return;

    const fields = [
        locateButton,
        clearButton,
        latitudeInput,
        longitudeInput,
        statusElement,
        coordinatesElement,

        addressInput,
        addressHint,
        quoteState,
        distanceElement,
        durationElement,
        shippingElement,
        rateElement,
        estimateHint,
        retryQuoteButton
    ];

    // Guard: Leaflet & semua field harus tersedia
    if (
        typeof L === "undefined" ||
        fields.some(field => !field)
    ) {
        console.error(
            "Leaflet atau elemen peta pengiriman tidak tersedia."
        );

        if (statusElement) {
            statusElement.textContent =
                "Tidak dapat memuat peta. Silakan refresh halaman.";
        }

        if (locateButton) {
            locateButton.disabled = true;
        }

        if (clearButton) {
            clearButton.disabled = true;
        }

        return;
    }

    // ============================================================
    // MAP INITIALIZATION
    // ============================================================

    // Pusat peta default: Kota Malang
    const MALANG_CENTER = [-7.9666, 112.6326];

    const map = L.map(mapElement).setView(
        MALANG_CENTER,
        13
    );

    // Tile layer OpenStreetMap
    L.tileLayer(
        "https://tile.openstreetmap.org/{z}/{x}/{y}.png",
        {
            maxZoom: 19,

            attribution:
                '&copy; <a href="https://www.openstreetmap.org/copyright">' +
                'OpenStreetMap contributors</a>'
        }
    ).addTo(map);

    // Attribution Geoapify
    map.attributionControl.addAttribution(
        '<a href="https://www.geoapify.com/" ' +
        'target="_blank" rel="noopener noreferrer">' +
        'Geoapify</a>'
    );

    // State
    let marker = null;              // Pin pelanggan (draggable)
    let locationRequest = 0;        // Counter geolocation
    let deliveryRequest = 0;        // Counter delivery quote
    let addressRevision = 0;        // Counter manual address edit
    let lookupTimer = null;         // Debounce timer
    let quoteController = null;     // AbortController quote
    let addressController = null;   // AbortController address
    let storeMarker = null;         // Marker toko NovaPS
    let distanceLine = null;        // Garis toko-pelanggan

    const rupiah = new Intl.NumberFormat("id-ID");

    // Track manual address edit
    addressInput.addEventListener("input", () => {
        addressRevision++;
    });

    // ============================================================
    // LOCATE BUTTON UI
    // ============================================================
    const locateIcon = locateButton.querySelector("svg");

    const locateLabel = document.createElement("span");
    locateLabel.textContent = "Gunakan Lokasi Saya";

    if (locateIcon) {
        locateButton.replaceChildren(
            locateIcon,
            locateLabel
        );
    } else {
        locateButton.replaceChildren(locateLabel);
    }

    /**
     * Update UI locating state
     * @param {boolean} isLocating
     */
    function setLocating(isLocating) {
        locateButton.disabled = isLocating;

        locateButton.setAttribute(
            "aria-busy",
            String(isLocating)
        );

        locateLabel.textContent = isLocating
            ? "Mencari lokasi..."
            : "Gunakan Lokasi Saya";
    }

    /**
     * Cancel pending geolocation request
     */
    function cancelLocationRequest() {
        locationRequest++;
        setLocating(false);
    }

    // ============================================================
    // STATUS & FORM SYNC
    // ============================================================
    function setStatus(message) {
        statusElement.textContent = message;
    }

    /**
     * Dispatch change event pada latitude/longitude inputs
     * Dipakai order-form.js untuk validasi form
     */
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

    // ============================================================
    // DELIVERY QUOTE & ADDRESS LOOKUP
    // ============================================================

    /**
     * Request ke API delivery
     * @param {string} endpoint - "quote" | "reverse-geocode"
     * @param {Object} coordinates - {delivery_latitude, delivery_longitude}
     * @param {AbortSignal} signal - Abort signal
     * @returns {Promise<Object>} result.data
     */
    async function requestDelivery(
        endpoint,
        coordinates,
        signal
    ) {
        const response = await fetch(
            `/api/delivery/${endpoint}.php`,
            {
                method: "POST",
                credentials: "same-origin",
                cache: "no-store",
                headers: {
                    "Content-Type": "application/json"
                },
                body: JSON.stringify(coordinates),
                signal
            }
        );

        const result = await response.json();

        if (
            !response.ok ||
            result.success !== true
        ) {
            throw new Error(
                result.message ||
                "Tidak dapat memuat informasi pengiriman."
            );
        }

        return result.data;
    }

    /**
     * Publish quote ke event bus untuk halaman lain
     * @param {Object|null} quote - Quote object atau null
     */
    function publishQuote(quote) {
        document.dispatchEvent(
            new CustomEvent(
                "novaps:delivery-quote",
                {
                    detail: {
                        quote
                    }
                }
            )
        );
    }

    /**
     * Hapus garis jarak toko-pelanggan
     */
    function removeDistanceLine() {
        if (distanceLine) {
            map.removeLayer(distanceLine);
            distanceLine = null;
        }
    }

    /**
     * Cancel semua delivery request pending
     */
    function cancelDeliveryRequests() {
        deliveryRequest++;

        clearTimeout(lookupTimer);
        lookupTimer = null;

        quoteController?.abort();
        addressController?.abort();

        quoteController = null;
        addressController = null;
    }

    /**
     * Reset tampilan quote ke default
     * @param {string} message - Pesan status
     */
    function resetDeliveryQuote(
        message = "Pilih lokasi pengiriman"
    ) {
        removeDistanceLine();

        distanceElement.textContent = "—";
        durationElement.textContent = "—";
        shippingElement.textContent = "—";

        rateElement.textContent =
            "Pilih tujuan pengiriman";

        estimateHint.textContent =
            "Jarak pengiriman diperkirakan menggunakan faktor koreksi. " +
            "Waktu tempuh perkiraan.";

        quoteState.textContent = message;

        retryQuoteButton.hidden = true;

        publishQuote(null);
    }

    /**
     * Render quote ke DOM & peta
     * @param {Object} quote - Data quote dari server
     */
    function renderDeliveryQuote(quote) {
        distanceElement.textContent =
            `${Number(quote.distance_km).toLocaleString(
                "id-ID",
                {
                    maximumFractionDigits: 3
                }
            )} km`;

        durationElement.textContent =
            `~${quote.travel_minutes} menit`;

        shippingElement.textContent =
            `Rp${rupiah.format(
                quote.shipping_cost
            )}`;

        rateElement.textContent =
            `Rp${rupiah.format(quote.rate_per_km)}/km` +
            ` · Dibulatkan ke Rp${rupiah.format(quote.rounding_step)}`;

        const straightLineDistance = Number(
            quote.straight_line_distance_km
        ).toLocaleString("id-ID", {
            maximumFractionDigits: 3
        });

        const distanceFactor = Number(
            quote.distance_factor
        ).toLocaleString("id-ID", {
            maximumFractionDigits: 2
        });

        estimateHint.textContent =
            `Jarak garis lurus: ${straightLineDistance} km. ` +
            `Faktor koreksi: ${distanceFactor}×. ` +
            "Waktu tempuh perkiraan dan tidak mempertimbangkan lalu lintas.";

        quoteState.textContent =
            "Estimasi siap";

        retryQuoteButton.hidden = true;

        // Posisi toko & pelanggan
        const storePosition = [
            quote.store_latitude,
            quote.store_longitude
        ];

        const customerPosition = [
            quote.delivery_latitude,
            quote.delivery_longitude
        ];

        // Marker toko (circle biru)
        if (!storeMarker) {
            storeMarker = L.circleMarker(
                storePosition,
                {
                    radius: 8,
                    color: "#ffffff",
                    weight: 2,
                    fillColor: "#4f46e5",
                    fillOpacity: 1,
                    interactive: true
                }
            ).addTo(map);

            storeMarker.bindTooltip("NovaPS");

        } else {
            storeMarker.setLatLng(storePosition);
        }

        // Garis jarak
        removeDistanceLine();

        distanceLine = L.polyline(
            [
                storePosition,
                customerPosition
            ],
            {
                color: "#6366f1",
                weight: 3,
                dashArray: "7 6",
                opacity: 0.85,
                interactive: false
            }
        ).addTo(map);

        publishQuote(quote);
    }

    /**
     * Load shipping quote dari server
     * @param {Object} coordinates
     * @param {number} requestId
     */
    async function loadDeliveryQuote(
        coordinates,
        requestId
    ) {
        quoteController = new AbortController();
        const controller = quoteController;

        const timeout = setTimeout(
            () => controller.abort(),
            10000 // 10 detik timeout
        );

        try {
            const quote = await requestDelivery(
                "quote",
                coordinates,
                controller.signal
            );

            // Cek stale request
            if (
                requestId !== deliveryRequest
            ) {
                return;
            }

            renderDeliveryQuote(quote);

        } catch (error) {
            if (
                requestId !== deliveryRequest
            ) {
                return;
            }

            resetDeliveryQuote(
                "Estimasi tidak tersedia"
            );

            retryQuoteButton.hidden = false;

        } finally {
            clearTimeout(timeout);

            if (quoteController === controller) {
                quoteController = null;
            }
        }
    }

    /**
     * Load alamat dari reverse geocoding
     * @param {Object} coordinates
     * @param {number} requestId
     * @param {number} revision
     */
    async function loadDeliveryAddress(
        coordinates,
        requestId,
        revision
    ) {
        addressController = new AbortController();
        const controller = addressController;

        const timeout = setTimeout(
            () => controller.abort(),
            12000 // 12 detik timeout
        );

        try {
            const result = await requestDelivery(
                "reverse-geocode",
                coordinates,
                controller.signal
            );

            // Cek stale request
            if (
                requestId !== deliveryRequest
            ) {
                return;
            }

            // Jika user sudah edit manual, jangan overwrite
            if (revision !== addressRevision) {
                addressHint.textContent =
                    "Alamat manual Anda dipertahankan.";
                return;
            }

            if (
                typeof result.address !== "string" ||
                result.address.trim() === ""
            ) {
                addressHint.textContent =
                    "Alamat tidak ditemukan. Silakan masukkan manual.";
                return;
            }

            addressInput.value =
                result.address;

            addressInput.dispatchEvent(
                new Event(
                    "input",
                    {
                        bubbles: true
                    }
                )
            );

            addressHint.textContent =
                "Alamat terdeteksi dari lokasi yang dipilih. " +
                "Anda bisa mengeditnya untuk akurasi lebih baik.";

        } catch (error) {
            if (
                requestId !== deliveryRequest
            ) {
                return;
            }

            addressHint.textContent =
                "Tidak dapat mendeteksi alamat. " +
                "Silakan masukkan atau konfirmasi manual.";

        } finally {
            clearTimeout(timeout);

            if (
                addressController === controller
            ) {
                addressController = null;
            }
        }
    }

    /**
     * Schedule delivery lookup (debounced 400ms)
     * Dipanggil setelah setPin
     */
    function scheduleDeliveryLookup() {
        cancelDeliveryRequests();

        resetDeliveryQuote(
            "Menghitung..."
        );

        const coordinates = {
            delivery_latitude:
                Number(latitudeInput.value),

            delivery_longitude:
                Number(longitudeInput.value)
        };

        const requestId = deliveryRequest;
        const revision = addressRevision;

        addressHint.textContent =
            "Mendeteksi alamat pengiriman...";

        lookupTimer = setTimeout(() => {
            // Hitung ongkir independen
            loadDeliveryQuote(
                coordinates,
                requestId
            );

            // Address lookup opsional
            loadDeliveryAddress(
                coordinates,
                requestId,
                revision
            );

        }, 400);
    }

    // ============================================================
    // RETRY QUOTE BUTTON
    // ============================================================
    retryQuoteButton.addEventListener(
        "click",
        () => {
            // Validasi koordinat
            if (
                latitudeInput.value === "" ||
                longitudeInput.value === ""
            ) {
                return;
            }

            quoteController?.abort();

            resetDeliveryQuote(
                "Menghitung..."
            );

            // Hanya retry shipping quote (jangan request Geoapify lagi)
            loadDeliveryQuote(
                {
                    delivery_latitude:
                        Number(latitudeInput.value),

                    delivery_longitude:
                        Number(longitudeInput.value)
                },
                deliveryRequest
            );
        }
    );

    // ============================================================
    // SET DELIVERY PIN
    // ============================================================
    /**
     * Set pin lokasi pengiriman
     * @param {number} lat - Latitude
     * @param {number} lng - Longitude
     * @param {boolean} zoom - Zoom ke lokasi
     * @returns {boolean} True jika berhasil
     */
    function setPin(lat, lng, zoom = false) {
        const latitude = Number(lat);
        const longitude = Number(lng);

        // Validasi koordinat
        const valid =
            Number.isFinite(latitude) &&
            Number.isFinite(longitude) &&
            latitude >= -90 &&
            latitude <= 90 &&
            longitude >= -180 &&
            longitude <= 180;

        if (!valid) {
            setStatus(
                "Koordinat tidak valid. Silakan pilih lokasi lain."
            );
            return false;
        }

        const position = [
            latitude,
            longitude
        ];

        // Buat marker baru atau update existing
        if (!marker) {
            marker = L.marker(position, {
                draggable: true
            }).addTo(map);

            // Drag start: cancel requests, reset quote
            marker.on("dragstart", () => {
                cancelLocationRequest();
                cancelDeliveryRequests();
                resetDeliveryQuote(
                    "Memilih lokasi..."
                );

                latitudeInput.value = "";
                longitudeInput.value = "";
                notifyLocationChange();
            });

            // Drag end: setPin dengan posisi baru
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

        // Update hidden inputs (7 desimal)
        latitudeInput.value =
            latitude.toFixed(7);

        longitudeInput.value =
            longitude.toFixed(7);

        // Tampilkan koordinat
        coordinatesElement.textContent =
            `Latitude: ${latitudeInput.value} | ` +
            `Longitude: ${longitudeInput.value}`;

        setStatus(
            "Pastikan pin sesuai dengan tujuan pengiriman Anda."
        );

        // Zoom ke lokasi jika diminta
        if (zoom) {
            map.setView(position, 17);
        }

        // Trigger delivery lookup (debounced)
        scheduleDeliveryLookup();

        notifyLocationChange();

        return true;
    }

    // ============================================================
    // MANUAL LOCATION SELECTION (Map Click)
    // ============================================================
    map.on("click", event => {
        cancelLocationRequest();
        setPin(
            event.latlng.lat,
            event.latlng.lng
        );
    });

    // ============================================================
    // BROWSER GEOLOCATION (GPS)
    // ============================================================
    locateButton.addEventListener("click", () => {
        // Cek dukungan browser
        if (!navigator.geolocation) {
            setStatus(
                "Browser Anda tidak mendukung akses lokasi. " +
                "Silakan pilih lokasi secara manual."
            );
            return;
        }

        // Cek secure context (HTTPS/localhost)
        if (!window.isSecureContext) {
            setStatus(
                "Akses lokasi memerlukan koneksi aman (HTTPS). " +
                "Silakan pilih lokasi secara manual."
            );
            return;
        }

        const requestId = ++locationRequest;
        setLocating(true);

        setStatus(
            "Mencari lokasi Anda saat ini..."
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
                        true // zoom ke lokasi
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
                        1: // PERMISSION_DENIED
                            "Izin lokasi ditolak. " +
                            "Silakan pilih lokasi secara manual.",

                        2: // POSITION_UNAVAILABLE
                            "Lokasi saat ini tidak tersedia. " +
                            "Silakan pilih lokasi di peta.",

                        3: // TIMEOUT
                            "Permintaan lokasi timeout. " +
                            "Coba lagi atau pilih lokasi manual."
                    };

                    setStatus(
                        messages[error.code] ||
                        "Tidak dapat menentukan lokasi Anda."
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
                "Tidak dapat mengakses lokasi Anda. " +
                "Silakan pilih secara manual di peta."
            );

            console.error(
                "Kesalahan geolocation:",
                error
            );
        }
    });

    // ============================================================
    // CLEAR DELIVERY PIN
    // ============================================================
    clearButton.addEventListener("click", () => {
        cancelLocationRequest();
        cancelDeliveryRequests();
        resetDeliveryQuote();

        addressHint.textContent =
            "Pilih lokasi baru di peta " +
            "dan konfirmasi alamat pengiriman.";

        if (marker) {
            map.removeLayer(marker);
            marker = null;
        }

        latitudeInput.value = "";
        longitudeInput.value = "";
        coordinatesElement.textContent = "";

        setStatus(
            "Pilih tujuan pengiriman Anda di peta."
        );

        notifyLocationChange();
    });

    // ============================================================
    // FINAL INITIALIZATION
    // ============================================================
    clearButton.disabled = true;

    window.addEventListener("load", () => {
        map.invalidateSize();
    });
})();