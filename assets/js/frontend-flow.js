/* Yatoon booking form: service selection, guests, prices, steps, options, staff and availability. Loaded after frontend.js. */
(function (window, $) {
'use strict';
const __ = window.wp && window.wp.i18n && typeof window.wp.i18n.__ === 'function' ? function (s) { return window.wp.i18n.__(s, 'yatoon-booking-system'); } : function (s) { return s; };
const _x = window.wp && window.wp.i18n && typeof window.wp.i18n._x === 'function' ? function (s, c) { return window.wp.i18n._x(s, c, 'yatoon-booking-system'); } : function (s) { return s; };
const { ysSiteNow, ysSiteOffsetMin, ysFormatMoney, ysPriceVaries, ysSelectionPriceVaries, ysMoneyFrom, ysCalcDeposit, validateBookingPhone, validateUSPhone, showFieldError, showPhoneError, validateCustomerName, validateCustomerEmail, ysFocusTrap } = window.YatoonBookingHelpers;
window.YatoonDefineMethods(window.YatoonSquareBookingForm, {

        
        getFirstName(fullName) {
            if (!fullName) return '';
            const anyNames = ['any', 'female', 'male'].map(preference => this._genderAnyName(preference));
            if (anyNames.includes(fullName)) return fullName;
            if ([__('Any available female technician'), __('Any available female professional')].includes(fullName)) return this._genderAnyName('female');
            if ([__('Any available male technician'), __('Any available male professional')].includes(fullName)) return this._genderAnyName('male');
            if (['Any staff', 'Any Staff', __('Any technician'), this._genderAnyName('any'), __('Any professional'), __('Any available professional')].includes(fullName)) return this._genderAnyName('any');
            return fullName.trim().split(/\s+/)[0];
        },

        _staffDisplayName(name) {
            const anyNames = ['any', 'female', 'male'].map(preference => this._genderAnyName(preference));
            if ([__('Any available female technician'), __('Any available female professional')].includes(name)) return this._genderAnyName('female');
            if ([__('Any available male technician'), __('Any available male professional')].includes(name)) return this._genderAnyName('male');
            return ['Any staff', 'Any Staff', __('Any technician'), this._genderAnyName('any'), __('Any professional'), __('Any available professional')].concat(anyNames).includes(name) ? this._genderAnyName('any') : (name || this._genderAnyName('any'));
        },

        _staffTitleConfig() {
            return (window.yatoonData && window.yatoonData.bookingLabels && window.yatoonData.bookingLabels.staffTitle) || { singular: __('professional'), plural: __('professionals'), article: 'a' };
        },

        _staffTitle(kind) {
            const config = this._staffTitleConfig();
            return config[kind || 'singular'] || __('professional');
        },

        _staffTitleCase() {
            const value = this._staffTitle('singular');
            return value ? value.charAt(0).toLocaleUpperCase() + value.slice(1) : __('Professional');
        },

        _staffTitleArticle() {
            return 'an' === this._staffTitleConfig().article ? 'an' : 'a';
        },

        _staffSelectHeading(action) {
            const article = this._staffTitleArticle();
            const template = 'an' === article
                ? ( 'Select' === action ? __('Select an %s') : __('Choose an %s') )
                : ( 'Select' === action ? __('Select a %s') : __('Choose a %s') );
            return template.replace('%s', this._staffTitle('singular'));
        },

        _peopleCount(services) {
            const labels = [];
            (services || []).forEach((s) => {
                const label = s && s.guestLabel ? s.guestLabel : 'Me';
                if (!labels.includes(label)) labels.push(label);
            });
            return labels.length || 1;
        },

        _selectionSummaryLabel() {
            let services = [];
            if (this.bookingCart && this.bookingCart.length) {
                this.bookingCart.forEach((item) => {
                    if (item.services && item.services.length) {
                        services = services.concat(item.services);
                    } else if (item.service) {
                        services.push({ service: item.service, guestLabel: item.guestLabel || 'Me' });
                    }
                });
            } else if (this.pendingServices && this.pendingServices.length) {
                services = this.pendingServices.slice();
            } else if (this.selectedService) {
                services = [{ service: this.selectedService, guestLabel: this._nextGuestLabel || 'Me' }];
            }

            const serviceCount = services.length;
            if (!serviceCount) return '';
            const peopleCount = this._peopleCount(services);
            const svcText = (serviceCount === 1 ? __('%s service') : __('%s services')).replace('%s', serviceCount);
            return peopleCount > 1 ? svcText + ' · ' + peopleCount + ' ' + __('people') : svcText;
        },

        _getNextGuestLabel(existingLabels) {
            const labels = existingLabels || [];
            const guestLabels = labels.filter(label => label && label !== 'Me');
            if (!guestLabels.length) return __('Guest 1');
            let maxGuestNum = 0;
            guestLabels.forEach(label => {
                const match = String(label).match(/^Guest(?:\s+(\d+))?$/i);
                if (match) maxGuestNum = Math.max(maxGuestNum, parseInt(match[1] || '1', 10));
            });
            let nextNum = Math.max(maxGuestNum + 1, guestLabels.length + 1);
            while (labels.indexOf('Guest ' + nextNum) !== -1) nextNum++;
            return 'Guest ' + nextNum;
        },

        _displayGuestLabel(label) {
            return label === 'Guest' ? __('Guest 1') : (!label || label === 'Me' ? __('Me') : label);
        },

        _maxGuestsTogether() {
            const raw = yatoonData && yatoonData.maxGuestsTogether;
            const parsed = parseInt(raw, 10);
            if (isNaN(parsed)) return 2;
            return Math.max(0, parsed);
        },

        _isGroupAppointmentSelected() {
            const $selected = $('.sbs-appt-type-card.active').first();
            const type = String($selected.data('type') || '').toLowerCase();
            // The appointment-type cards are hidden while choosing services and
            // can be re-rendered/restored without their active class. The stored
            // intent is the authoritative state throughout the multi-step flow.
            return !!window._sbsGroupIntent || type === 'group';
        },

        _isGroupAppointmentFlow() {
            if (this._isGroupAppointmentSelected()) return true;
            return (this.pendingServices || []).some(function(service) {
                return service.groupAppointment === true || (service.guestLabel && service.guestLabel !== 'Me');
            });
        },

        _guestLabelsInProgress() {
            const seen = [];
            (this.pendingServices || []).forEach((service) => {
                const label = service.guestLabel || 'Me';
                if (label !== 'Me' && seen.indexOf(label) === -1) {
                    seen.push(label);
                }
            });
            return seen;
        },

        _addGuestTogether() {
            const maxGuests = this._maxGuestsTogether();
            if (maxGuests <= 0) {
                this._showToast(__('Guest booking is not available for this visit.'), 'error');
                return false;
            }

            const existingGuestLabels = this._guestLabelsInProgress();
            if (existingGuestLabels.length >= maxGuests) {
                const guestWord = maxGuests === 1 ? 'guest' : 'guests';
                this._showToast(__('You can add up to') + ' ' + maxGuests + ' ' + guestWord + ' ' + __('with this booking.'), 'error');
                return false;
            }

            const existingLabels = (this.pendingServices || []).map((service) => service.guestLabel || 'Me');
            const newLabel = this._getNextGuestLabel(existingLabels);
            this._guestCount = Math.max(this._guestCount || 0, existingGuestLabels.length) + 1;
            this._promptGuestName(newLabel);
            return true;
        },

        _normalizeGuestName(value) {
            return String(value || '').replace(/\s+/g, ' ').trim().slice(0, 40);
        },

        _promptGuestName(defaultLabel) {
            const self = this;
            const fallbackLabel = defaultLabel || this._getNextGuestLabel((this.pendingServices || []).map(s => s.guestLabel || 'Me'));
            $('#sbs-guest-name-overlay').remove();

            const safeLabel = this._esc(this._displayGuestLabel(fallbackLabel));
            const overlay = $(`<div id="sbs-guest-name-overlay" role="dialog" aria-modal="true" aria-labelledby="sbs-guest-name-title" aria-describedby="sbs-guest-name-description" style="
                position:fixed;inset:0;background:rgba(17,24,39,.32);z-index:9995;
                display:flex;align-items:center;justify-content:center;padding:18px;">
                <div style="background:#fff;border-radius:16px;width:100%;max-width:420px;box-shadow:0 18px 50px rgba(15,23,42,.18);padding:20px;">
                    <h3 id="sbs-guest-name-title" style="margin:0 0 6px;font-size:20px;line-height:1.2;color:#111827;font-weight:800;">${safeLabel} ${__('name')}</h3>
                    <p id="sbs-guest-name-description" style="margin:0 0 14px;font-size:13px;line-height:1.45;color:#6b7280;">${__('Name is optional. You can keep')} ${safeLabel}.</p>
                    <input type="text" id="sbs-guest-name-input" maxlength="40" autocomplete="off" placeholder="${__('Name (optional)')}"
                        style="width:100%;box-sizing:border-box;border:1px solid #d1d5db;border-radius:10px;padding:12px 13px;font-size:16px;color:#111827;outline:none;">
                    <div style="display:flex;gap:10px;justify-content:flex-end;margin-top:16px;flex-wrap:wrap;">
                        <button type="button" id="sbs-guest-use-default"
                            style="background:#fff;color:#374151;border:1px solid #d1d5db;border-radius:999px;padding:11px 16px;font-size:13px;font-weight:700;cursor:pointer;">
                            ${__('Use')} ${safeLabel}
                        </button>
                        <button type="button" id="sbs-guest-save-name"
                            style="background:#43a047;color:#fff;border:none;border-radius:999px;padding:11px 18px;font-size:13px;font-weight:800;cursor:pointer;">
                            ${__('Save & Continue')}
                        </button>
                    </div>
                </div>
            </div>`);

            let release = function() {};
            const close = function(next) {
                overlay.remove();
                release();
                if (typeof next === 'function') next();
            };

            const continueWith = function(label) {
                const normalized = self._normalizeGuestName(label) || fallbackLabel;
                if (normalized.toLowerCase() === 'me') {
                    self._showToast(__('Please use a guest name instead of Me.'), 'error');
                    return;
                }
                const existing = self._guestLabelsInProgress().map(existingLabel => existingLabel.toLowerCase());
                if (normalized !== fallbackLabel && existing.indexOf(normalized.toLowerCase()) !== -1) {
                    self._showToast(__('That guest is already added. Add a service to that guest or use a different name.'), 'error');
                    return;
                }
                close(function() { self._enterServiceSelection(normalized, true); });
            };

            $('body').append(overlay);
            release = ysFocusTrap(overlay, function() { close(function() { self._showGuestReviewScreen(); }); });
            const $input = overlay.find('#sbs-guest-name-input');
            setTimeout(() => $input.trigger('focus'), 40);
            overlay.on('click', '#sbs-guest-use-default', function() {
                continueWith(fallbackLabel);
            });
            overlay.on('click', '#sbs-guest-save-name', function() {
                continueWith($input.val());
            });
            overlay.on('keydown', '#sbs-guest-name-input', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    continueWith($input.val());
                } else if (e.key === 'Escape') {
                    e.preventDefault();
                    close(function() { self._showGuestReviewScreen(); });
                }
            });
            overlay.on('click', function(e) {
                if (e.target === overlay[0]) $input.trigger('focus');
            });
        },

        _serviceCatalogDuration(s) {
            if (!s) return 0;
            const opts = s.options || [];
            if (!s.service && opts.length === 0) return 0;
            const baseDur = parseInt(s.service && s.service.duration) || 0;
            const mainOpts = opts.filter(o => !o.is_addon);
            const addonDur = opts.filter(o => o.is_addon)
                .reduce((sum, o) => sum + (parseInt(o.duration) || 0), 0);
            const mainDur = mainOpts.length > 0
                ? Math.max(...mainOpts.map(o => parseInt(o.duration) || baseDur))
                : baseDur;
            return Math.max(1, mainDur + addonDur);
        },

        _staffCacheKey(serviceId) {
            return String(yatoonData.locationId || 0) + ':' + String(serviceId);
        },

        _anyStaffDurations(s) {
            if (!s || !s.service || !s.staff || Number(s.staff.id) !== 0) return [];
            const cached = this._staffCache[this._staffCacheKey(s.service.id)];
            const preloaded = this._getPreloadedServiceStaff(s.service.id);
            const named = this._filterGenderStaff(cached || (preloaded && preloaded.staff) || [], this._genderPreferenceFor(s)).filter(staff => Number(staff.id) > 0);
            return named.map(staff => this._serviceDuration(Object.assign({}, s, { staff, confirmed_duration_minutes: 0 })));
        },

        _serviceDurationRange(s) {
            const duration = this._serviceDuration(s);
            if (!s || Number(s.confirmed_duration_minutes) > 0) return [duration, duration];
            const durations = this._anyStaffDurations(s);
            return durations.length ? [Math.min(...durations), Math.max(...durations)] : [duration, duration];
        },

        _itemDurationRange(item) {
            const confirmed = Number(item && item.confirmed_duration_minutes) || 0;
            if (confirmed > 0) return [confirmed, confirmed];
            const rows = item && item.services ? item.services : [{ service: item.service, options: item.options || [], staff: item.staff }];
            return this._appointmentDurationRange(rows);
        },

        _cartDurationRange() {
            return this.bookingCart.reduce((total, item) => {
                const range = this._itemDurationRange(item);
                return [total[0] + range[0], total[1] + range[1]];
            }, [0, 0]);
        },

        _displayItemDuration(item) { return this._formatDurationRange(this._itemDurationRange(item)); },

        _resolvedCartStaff(item, row, index) {
            const named = Number(row.staff && row.staff.id) || 0;
            if (named) return named;
            const local = item.dateTime && item.dateTime.local_staff_map;
            if (local && Number(local[index]) > 0) return Number(local[index]);
            let map = item.dateTime && item.dateTime.staff_map;
            if (typeof map === 'string') { try { map = JSON.parse(map); } catch (e) { map = null; } }
            const squareId = map && map[index];
            const cached = row.service && this._staffCache[this._staffCacheKey(row.service.id)];
            const preload = row.service && this._getPreloadedServiceStaff(row.service.id);
            const staff = (cached || (preload && preload.staff) || []).find(staff => squareId && String(staff.square_id) === String(squareId));
            return staff ? Number(staff.id) : 0;
        },

        _cartBusyWindows() {
            const result = [];
            this.bookingCart.forEach(item => {
                if (!item.dateTime || !item.dateTime.start_at) return;
                const rows = item.services || [{ service: item.service, options: item.options || [], staff: item.staff }];
                const resolvedRows = rows.map((row, index) => {
                    const staffId = this._resolvedCartStaff(item, row, index);
                    const cached = row.service ? this._staffCache[this._staffCacheKey(row.service.id)] : null;
                    const preloaded = row.service && this._getPreloadedServiceStaff(row.service.id);
                    const employee = (cached || (preloaded && preloaded.staff) || []).find(staff => Number(staff.id) === staffId);
                    return employee ? Object.assign({}, row, { staff: employee }) : row;
                });
                const offsets = this._serviceOffsetsByGuest(resolvedRows);
                rows.forEach((row, index) => {
                    const staffId = this._resolvedCartStaff(item, row, index);
                    if (!staffId) return; // An unresolved choice does not occupy every employee.
                    const raw = this._staffCache[this._staffCacheKey(row.service.id)] || [];
                    const resolved = raw.find(staff => Number(staff.id) === staffId);
                    const duration = this._serviceDuration(resolvedRows[index]);
                    result.push({ staff_id: staffId, start_at: new Date(new Date(item.dateTime.start_at).getTime() + offsets[index] * 60000).toISOString(), duration });
                });
            });
            return result;
        },

        _formatDurationRange(range) {
            const minimum = parseInt(range && range[0], 10) || 0;
            const maximum = parseInt(range && range[1], 10) || minimum;
            return minimum > 0 && maximum > minimum ? `${minimum}–${maximum}` : String(maximum || minimum);
        },

        _appointmentDurationRange(services) {
            const byGuest = {};
            (services || []).forEach(service => {
                const guest = service.guestLabel || 'Me';
                const range = this._serviceDurationRange(service);
                if (!byGuest[guest]) byGuest[guest] = [0, 0];
                byGuest[guest][0] += range[0];
                byGuest[guest][1] += range[1];
            });
            const ranges = Object.values(byGuest);
            if (!ranges.length) return [0, 0];
            return [Math.max.apply(null, ranges.map(range => range[0])), Math.max.apply(null, ranges.map(range => range[1]))];
        },

        _serviceDuration(s) {
            if (!s) return 0;
            const confirmedDuration = parseInt(s.confirmed_duration_minutes, 10) || 0;
            if (confirmedDuration > 0) return confirmedDuration;
            const anyDurations = this._anyStaffDurations(s);
            if (anyDurations.length) return Math.max(...anyDurations);
            const baseDur = parseInt(s.service && s.service.duration) || 0;
            const catalogDuration = this._serviceCatalogDuration(s);
            if (catalogDuration < 1) return 0;
            // Same-version replacements may restore an older staff snapshot.
            // Use fresh public metadata without discarding the customer's cart.
            const preloaded = s.service && this._getPreloadedServiceStaff(s.service.id);
            const cached = s.service && this._staffCache[this._staffCacheKey(s.service.id)];
            const staffMetadata = (cached || (preloaded && preloaded.staff) || []).find(staff => Number(staff.id) > 0 && s.staff && Number(staff.id) === Number(s.staff.id)) || s.staff;
            const staffDur = parseInt(staffMetadata && staffMetadata.duration_minutes) || 0;
            const staffDefault = parseInt(staffMetadata && staffMetadata.default_duration_minutes) || baseDur;
            const staffDelta = staffDur > 0 ? staffDur - staffDefault : 0;
            const optionDurations = (staffMetadata && staffMetadata.option_durations && typeof staffMetadata.option_durations === 'object')
                ? staffMetadata.option_durations
                : {};
            let specificDelta = 0;
            let hasSpecificMain = false;
            (s.options || []).forEach(option => {
                const optionId = String(option.id);
                const specific = parseInt(optionDurations[optionId] || optionDurations[option.id], 10) || 0;
                if (specific < 1) return;
                specificDelta += specific - (parseInt(option.duration, 10) || 0);
                if (!option.is_addon) hasSpecificMain = true;
            });
            return Math.max(1, catalogDuration + (hasSpecificMain ? 0 : staffDelta) + specificDelta);
        },

        _durationByGuest(services) {
            const groups = {};
            (services || []).forEach((s) => {
                const label = s.guestLabel || 'Me';
                groups[label] = (groups[label] || 0) + this._serviceDuration(s);
            });
            const totals = Object.values(groups);
            return {
                groups,
                totalDuration: totals.length ? Math.max.apply(null, totals) : 0
            };
        },

        _getItemVisitDuration(item) {
            const confirmedDuration = parseInt(item && item.confirmed_duration_minutes, 10) || 0;
            if (confirmedDuration > 0) return confirmedDuration;
            if (item && item.services && item.services.length) {
                return this._durationByGuest(item.services).totalDuration;
            }
            return this.getItemDuration(item);
        },

        _confirmedBookingItems(items, responses) {
            const bookings = Array.isArray(items) ? items : [];
            const results = Array.isArray(responses) ? responses : [];
            return bookings.map((item, bookingIndex) => {
                const data = results[bookingIndex] && results[bookingIndex].success && results[bookingIndex].data
                    ? results[bookingIndex].data
                    : null;
                const confirmed = data && Array.isArray(data.confirmed_services) ? data.confirmed_services : [];
                const startAt = data && data.start_at ? data.start_at : (confirmed[0] && confirmed[0].start_at ? confirmed[0].start_at : '');
                if (!startAt && !confirmed.length) return item;

                const claimed = {};
                const matchConfirmed = (entry) => {
                    const serviceId = String(entry && entry.service && entry.service.id ? entry.service.id : '');
                    const guestLabel = String(entry && entry.guestLabel ? entry.guestLabel : '');
                    let matchIndex = confirmed.findIndex((candidate, index) => {
                        if (claimed[index] || String(candidate.service_id || '') !== serviceId) return false;
                        return !candidate.guest_label || String(candidate.guest_label) === guestLabel;
                    });
                    if (matchIndex < 0) {
                        matchIndex = confirmed.findIndex((candidate, index) => !claimed[index] && String(candidate.service_id || '') === serviceId);
                    }
                    if (matchIndex < 0) return null;
                    claimed[matchIndex] = true;
                    return confirmed[matchIndex];
                };
                const applyConfirmed = (entry) => {
                    const actual = matchConfirmed(entry);
                    if (!actual) return entry;
                    return Object.assign({}, entry, {
                        staff: Object.assign({}, entry.staff || {}, {
                            id: actual.staff_id || (entry.staff && entry.staff.id) || 0,
                            name: actual.staff_name || (entry.staff && entry.staff.name) || '',
                        }),
                        confirmed_duration_minutes: parseInt(actual.duration_minutes, 10) || 0,
                    });
                };

                const normalized = Object.assign({}, item);
                if (startAt) {
                    normalized.dateTime = Object.assign({}, item.dateTime || {}, { start_at: startAt });
                }
                if (item.services && item.services.length) {
                    normalized.services = item.services.map(applyConfirmed);
                } else if (confirmed[0]) {
                    normalized.staff = Object.assign({}, item.staff || {}, {
                        id: confirmed[0].staff_id || (item.staff && item.staff.id) || 0,
                        name: confirmed[0].staff_name || (item.staff && item.staff.name) || '',
                    });
                    normalized.confirmed_duration_minutes = parseInt(confirmed[0].duration_minutes, 10) || 0;
                }
                return normalized;
            });
        },

        _formatItemTimeRange(item, dateStr) {
            const visitDuration = this._getItemVisitDuration(item);
            const startLabel = (item && item.dateTime && item.dateTime.display) ? String(item.dateTime.display).trim() : '';
            const startAt = item && item.dateTime ? item.dateTime.start_at : null;
            const range = this._itemDurationRange(item);
            if (range[0] !== range[1]) return `${dateStr} &bull; ${this._esc(startLabel)}`;
            if (!startLabel || !visitDuration) {
                return dateStr && startLabel ? `${dateStr} at ${startLabel}` : (dateStr || startLabel || '');
            }
            const startDate = startAt ? new Date(startAt) : null;
            if (startDate && !isNaN(startDate.getTime())) {
                const endDate = new Date(startDate.getTime() + visitDuration * 60000);
                // FIX (4.4.3): startLabel comes from the server already in salon
                // time, but endLabel was formatted with the visitor's clock, so
                // the pair printed as "3:00 PM - 3:30 AM" whenever the visitor
                // was in a different timezone from the salon. Both ends must
                // use the same reference.
                //
                // 4.6.2: _siteFmtTime now follows the visitor's locale instead of
                // being pinned to en-US, so pairing the server's ASCII label with
                // a locally formatted end would read "3:00 PM - 15:30". Format
                // BOTH ends through _siteFmtTime (same timezone, same locale) and
                // fall back to the server label only if that yields nothing.
                const endLabel   = this._siteFmtTime(endDate);
                const startPretty = this._siteFmtTime(startDate) || startLabel;
                return `${dateStr} &bull; ${startPretty} &ndash; ${endLabel}`;
            }
            return `${dateStr} &bull; ${startLabel}`;
        },

        _isVirtualItem(item) {
            const configured = (yatoonData && Array.isArray(yatoonData.virtualServiceIds))
                ? yatoonData.virtualServiceIds.map(Number)
                : [];
            if (!configured.length || !item) return false;
            const services = item.services || [{ service: item.service }];
            return services.some(entry => configured.includes(Number(entry && entry.service ? entry.service.id : 0)));
        },

        /** Client-local companion time for virtual appointments on checkout. */
        _clientTimeRange(item) {
            if (!this._isVirtualItem(item) || !item.dateTime || !item.dateTime.start_at) return '';
            const clientTimezone = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
            const siteTimezone = (yatoonData && yatoonData.siteTimezone) ? String(yatoonData.siteTimezone) : '';
            if (!clientTimezone || clientTimezone === siteTimezone) return '';
            const start = new Date(item.dateTime.start_at);
            if (isNaN(start.getTime())) return '';
            const end = new Date(start.getTime() + this._getItemVisitDuration(item) * 60000);
            const date = start.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, { weekday:'short', month:'short', day:'numeric', timeZone:clientTimezone });
            const fmt = { hour:'numeric', minute:'2-digit', timeZone:clientTimezone, timeZoneName:'short' };
            return `${__('Your time:')} ${date}, ${start.toLocaleTimeString((window.yatoonData && yatoonData.customerLocale) || undefined, fmt)} – ${end.toLocaleTimeString((window.yatoonData && yatoonData.customerLocale) || undefined, fmt)}`;
        },

        _renderSuccessBookingSummary(items) {
            const $summary = $('#sbs-success-booking-summary');
            if (!$summary.length) return;
            const bookings = Array.isArray(items) ? items : [];
            if (!bookings.length) {
                $summary.empty().hide();
                return;
            }

            const allGuestLabels = [];
            bookings.forEach(item => {
                (item.services || []).forEach(entry => {
                    const label = entry.guestLabel || item.guestLabel || 'Me';
                    if (!allGuestLabels.includes(label)) allGuestLabels.push(label);
                });
            });
            const showGuestLabels = allGuestLabels.length > 1 || allGuestLabels.some(label => label !== 'Me');
            const checkoutTip = Math.max(0, parseFloat($('#sbs-tip-amount').val()) || 0);
            let totalPrice = 0;
            let html = `<h4>${bookings.length === 1 ? __('Appointment details') : __('Booking details')}</h4>`;

            bookings.forEach((item, bookingIndex) => {
                const services = item.services || [{ service: item.service, options: item.options || [], staff: item.staff, guestLabel: item.guestLabel || 'Me' }];
                const offsets = this._serviceOffsetsByGuest(services);
                const startAt = item.dateTime && item.dateTime.start_at ? new Date(item.dateTime.start_at) : null;
                const dateParts = item.dateTime && item.dateTime.date ? String(item.dateTime.date).split('-') : [];
                const dateObj = dateParts.length === 3
                    ? new Date(parseInt(dateParts[0], 10), parseInt(dateParts[1], 10) - 1, parseInt(dateParts[2], 10))
                    : startAt;
                const dateLabel = dateObj && !isNaN(dateObj.getTime())
                    ? dateObj.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })
                    : '';
                const bookingPrice = this.getItemPrice(item);
                const bookingVaries = this._itemPriceVaries(item);
                const bookingDuration = this._getItemVisitDuration(item);
                const clientTime = this._clientTimeRange(item);
                totalPrice += bookingPrice;

                const serviceRows = services.map((entry, serviceIndex) => {
                    const duration = this._serviceDuration(entry);
                    const serviceStart = startAt && !isNaN(startAt.getTime())
                        ? new Date(startAt.getTime() + (offsets[serviceIndex] || 0) * 60000)
                        : null;
                    const serviceEnd = serviceStart ? new Date(serviceStart.getTime() + duration * 60000) : null;
                    const timeLabel = serviceStart && serviceEnd
                        ? this._siteFmtTime(serviceStart) + ' \u2013 ' + this._siteFmtTime(serviceEnd)
                        : '';
                    const guestLabel = entry.guestLabel || item.guestLabel || 'Me';
                    const staffName = this._staffDisplayName(entry.staff && entry.staff.name);
                    const servicePrice = this._optionsPrice(entry.service, entry.options || []);
                    return `
                        <div class="sbs-success-service-row">
                            <div class="sbs-success-service-copy">
                                ${showGuestLabels ? `<span class="sbs-success-guest-label">${this._esc(this._displayGuestLabel(guestLabel))}</span>` : ''}
                                <strong>${this._svcDisplayLabelHtml(entry.service, entry.options || [])}</strong>
                                <span>${this._esc(staffName)}${timeLabel ? ' &bull; ' + this._esc(timeLabel) : ''}</span>
                            </div>
                            <span class="sbs-success-service-price">${ysMoneyFrom(servicePrice, this._priceVaries(entry.service, entry.options || []))}</span>
                        </div>`;
                }).join('');

                // 4.4.3: the confirmation card jumped straight from the service
                // price to the grand total, so with tax enabled the customer saw
                // an unexplained difference ($25.00 -> $27.50). Show the tax line
                // here too. `row` cannot be reused: it carries element IDs that
                // are already used by the sidebar summary on the same page.
                const taxParts = this._taxParts(bookingPrice);
                const bookingTip = bookingIndex === 0 ? checkoutTip : 0;
                html += `
                    <section class="sbs-success-booking-card">
                        ${bookings.length > 1 ? `<div class="sbs-success-booking-number">Appointment ${bookingIndex + 1}</div>` : ''}
                        ${dateLabel ? `<div class="sbs-success-date">${this._esc(dateLabel)}</div>` : ''}
                        ${clientTime ? `<div class="sbs-success-date">${this._esc(clientTime)}</div>` : ''}
                        ${serviceRows}
                        ${taxParts.hasTax ? `
                        <div class="sbs-success-booking-tax">
                            <span>${taxParts.label}</span>
                            <span>${ysFormatMoney(taxParts.amount)}</span>
                        </div>` : ''}
                        ${bookingTip > 0 ? `
                        <div class="sbs-success-booking-tax">
                            <span>${__('Tip')}</span>
                            <span>${ysFormatMoney(bookingTip)}</span>
                        </div>` : ''}
                        <div class="sbs-success-booking-total">
                            <span>${bookingDuration} ${__('min')}</span>
                            <strong>${ysMoneyFrom(taxParts.total + bookingTip, bookingVaries)}</strong>
                        </div>
                        ${bookings.length > 1 ? '' : this._variesNoteHtml(bookingVaries)}
                    </section>`;
            });

            if (bookings.length > 1) {
                const grandParts = this._taxParts(totalPrice);
                if (grandParts.hasTax) {
                    html += `<div class="sbs-success-booking-tax"><span>${grandParts.label}</span><span>${ysFormatMoney(grandParts.amount)}</span></div>`;
                }
                if (checkoutTip > 0) {
                    html += `<div class="sbs-success-booking-tax"><span>${__('Tip')}</span><span>${ysFormatMoney(checkoutTip)}</span></div>`;
                }
                const grandVaries = bookings.some((item) => this._itemPriceVaries(item));
                html += `<div class="sbs-success-grand-total"><span>${__('Total')}</span><strong>${ysMoneyFrom(grandParts.total + checkoutTip, grandVaries)}</strong></div>`;
                html += this._variesNoteHtml(grandVaries);
            }
            $summary.html(html).show();
        },

        _serviceOffsetsByGuest(services) {
            const totals = {};
            return (services || []).map((s) => {
                const label = s.guestLabel || 'Me';
                const offset = totals[label] || 0;
                totals[label] = offset + this._serviceDuration(s);
                return offset;
            });
        },

        // -- Time-aware staff conflict detection --------------------------------
        // All guests in a booking share the SAME start time (they run in parallel),
        // so a guest's Nth service overlaps in real time with whatever "Me" (or any
        // other guest) has scheduled during that same window - NOT with services
        // that simply come earlier in the pendingServices array.
        //
        // Returns the set of staff IDs (as strings) already booked (via
        // pendingServices) during the real-time window [myStart, myEnd), where
        // myStart/myEnd are minutes-from-appointment-start.
        //
        // excludeEntry: pass the pendingServices entry to skip (e.g. when editing
        // a service already in the list, so it doesn't conflict with itself).
        _computeBusyStaffIds(myStart, myEnd, excludeEntry) {
            const self = this;
            const busyIds = new Set();
            const offsets = self._serviceOffsetsByGuest(self.pendingServices);
            self.pendingServices.forEach(function(ps, i) {
                if (excludeEntry && ps === excludeEntry) return; // skip self
                if (!ps.staff || !ps.staff.id || Number(ps.staff.id) === 0) return; // "Any staff" doesn't block anyone specific
                const start = offsets[i];
                const end   = start + self._serviceDuration(ps);
                if (start < myEnd && end > myStart) {
                    busyIds.add(String(ps.staff.id));
                }
            });
            return busyIds;
        },

        // Start offset (minutes from appointment start) for a NEW service about to be
        // added for guestLabel, given what's already in pendingServices for that guest.
        _nextOffsetForGuest(guestLabel) {
            const label = guestLabel || 'Me';
            return (this.pendingServices || [])
                .filter(function(ps) { return (ps.guestLabel || 'Me') === label; })
                .reduce((sum, ps) => sum + this._serviceDuration(ps), 0);
        },

        _renderGuestContactFields() {
            const $wrap = $('#sbs-guest-contact-fields');
            if (!$wrap.length) return;
            $wrap.empty().hide();
        },

        _collectGuestContacts() {
            const contacts = {};
            $('.sbs-guest-contact-card').each(function() {
                const label = $(this).data('guest-label') || '';
                if (!label) return;
                const name = String($(this).find('.sbs-guest-name').val() || '').trim();
                const phone = String($(this).find('.sbs-guest-phone').val() || '').trim();
                if (name || phone) {
                    contacts[label] = { name, phone };
                }
            });
            return contacts;
        },

        // Filter out option names that simply repeat the service name or category name
        // e.g. "Custom Design / Nail Art + Custom Design / Nail Art" ->just show service name
        _filterOptNames(options, service) {
            if (!options || options.length === 0) return [];
            const svcName  = (service && service.name     || '').trim().toLowerCase();
            const catName  = (service && service.category || '').trim().toLowerCase();
            const fullName = catName ? (catName + ' \u2014 ' + svcName) : svcName;
            return options.filter(o => {
                const n = (o.name || '').trim().toLowerCase();
                // Hide only the exact generic variation, regardless of its group.
                if ('regular' === n) return false;
                if (o.is_addon) return true; // keep meaningful add-ons
                return n !== svcName && n !== catName && n !== fullName;
            });
        },

        _cleanServiceLabelText(label) {
            return (label || '').replace(/^\s*with\s+/i, '').trim();
        },

        _splitServiceDisplayNote(label) {
            const text = (label || '').trim();
            const match = text.match(/\s*\((price\s+varies[^)]*)\)\s*$/i);
            if (!match) return { name: text, note: '' };
            return {
                name: text.slice(0, match.index).trim(),
                note: match[1].trim()
            };
        },

        _svcDisplayLabelHtml(service, options) {
            const parts = this._splitServiceDisplayNote(this._svcDisplayLabel(service, options));
            const note = parts.note
                ? ` <span class="sbs-service-note">${this._esc(parts.note)}</span>`
                : '';
            return `${this._esc(parts.name)}${note}`;
        },

        _cleanOptionLabelText(label, serviceName) {
            let text = (label || '').trim();
            const svc = (serviceName || '').trim();
            if (svc && text.toLowerCase().indexOf(svc.toLowerCase()) === 0) {
                text = text.slice(svc.length).replace(/^[\s\-\u2013\u2014:]+/, '').trim();
            }
            return text;
        },

        // Returns a concise display label for a service+options combo.
        // Priority: include the parent service before a meaningful main option.
        //   - Has meaningful options ->show "Service - Option", e.g. "Regular Pedicure - Regular Polish/No Polish"
        //   - No options (or options just repeat service name) ->show service name only, e.g. "Acrylic Gel"
        // The category prefix (e.g. "Nail Enhancements - ") is intentionally omitted
        // to keep the display short and clean.
        _svcDisplayLabel(service, options) {
            if (!service) return '';
            const svcName = (service.name || '').trim();
            // Filter before either branch so the extra-name pass cannot add
            // a generic Square variation back after it was hidden above.
            const opts    = this._filterOptNames(options || [], service);
            if (opts.length === 0) return this._cleanServiceLabelText(svcName);

            // Separate main (single-select) from add-ons
            const mainOpts  = opts.filter(o => !o.is_addon);
            const addonOpts = opts.filter(o => o.is_addon);

            // Base: always keep the parent service visible; append the concrete option when useful.
            const filteredMain = this._filterOptNames(mainOpts, service);
            const mainName = filteredMain
                .map(o => this._cleanOptionLabelText(o.name, svcName))
                .filter(Boolean)
                .join(', ');
            let baseName = mainName
                ? (svcName + ' - ' + mainName)
                : svcName;

            // Collect all extra names to append: add-ons + any non-addon opts with different names
            // This catches cases where group_name mismatch causes add-ons to appear as mainOpts
            const extraNames = [];
            // Add-ons always appended
            addonOpts.forEach(o => {
                const n = this._cleanOptionLabelText(o.name, svcName);
                if (n && !extraNames.includes(n)) extraNames.push(n);
            });
            // Also append main opts whose names differ from service AND from baseName
            mainOpts.forEach(o => {
                const n = this._cleanOptionLabelText(o.name, svcName);
                if (n.toLowerCase() !== svcName.toLowerCase() &&
                    mainName.toLowerCase().indexOf(n.toLowerCase()) === -1 &&
                    baseName.toLowerCase().indexOf(n.toLowerCase()) === -1 &&
                    !extraNames.includes(n)) {
                    extraNames.push(n);
                }
            });

            if (extraNames.length > 0) {
                return this._cleanServiceLabelText(baseName + ', ' + extraNames.join(', '));
            }
            return this._cleanServiceLabelText(baseName);
        },

        // Returns the correct confirm button label based on cart size (single vs plural)
        // and applies the matching CSS class for styling.
        _applyConfirmBtn() {
            if (this._bookingRecoveryState && !this._bookingRecoveryState.safeToRetry) {
                $('.sbs-btn-submit').text(this._bookingRecoveryState.uncertain || this._bookingRecoveryState.confirmedCount
                    ? __('Check booking status') : __('Review appointment'));
                return;
            }
            const isMulti = this.bookingCart.length > 1;
            const label = isMulti
                ? ((yatoonData.btnLabels && yatoonData.btnLabels.confirm) || __('Confirm All Bookings'))
                : ((yatoonData.btnLabels && yatoonData.btnLabels.confirm_single) || __('Confirm Booking'));
            const $btn = $('.sbs-btn-submit');
            $btn.text(label);
            if (isMulti) {
                $btn.removeClass('sbs-btn-single');
            } else {
                $btn.addClass('sbs-btn-single');
            }
        },

        _requestCustomerFormSubmit() {
            if (this._handleBookingRecoveryAttempt()) return;
            const form = $('#sbs-customer-form').get(0);
            if (!form) {
                this.submitBooking();
                return;
            }

            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
                return;
            }

            if (typeof form.checkValidity === 'function' && !form.checkValidity()) {
                if (typeof form.reportValidity === 'function') {
                    form.reportValidity();
                }
                return;
            }

            this.submitBooking();
        },
        
        _getCurrentPrice() {
            return this._optionsPrice(this.selectedService, this.selectedOptions);
        },

        _getCurrentDuration() {
            return this._serviceDuration({
                service: this.selectedService,
                options: this.selectedOptions || [],
                staff: this.selectedStaff
            });
        },
        
        getItemPrice(item) {
            // Multi-service appointment: sum all services
            const services = item.services || [{ service: item.service, options: item.options }];
            return services.reduce((total, s) => total + this._optionsPrice(s.service, s.options), 0);
        },

        // Price for one service + its selected options: base price, adjusted by the
        // selected Main option's own modifier (if any), plus every selected Add-on's
        // modifier stacked on top. Add-ons must be summed (not maxed) so a genuinely
        // priced add-on (e.g. French Tips) actually adds to the total instead of being
        // silently dropped whenever a cheaper/free add-on is also selected.
        /**
         * Does this one service + its chosen options add up to a starting price?
         * A main option sets the service price. Add-ons only affect their own price.
         */
        _priceVaries(service, options) {
            return ysSelectionPriceVaries(service, options);
        },

        /** Same question for one cart item (which may hold several services). */
        _itemPriceVaries(item) {
            if (!item) return false;
            const services = item.services || [{ service: item.service, options: item.options }];
            return services.some((s) => this._priceVaries(s.service, s.options));
        },

        /**
         * Same question for everything the customer is currently booking, which
         * is what a Total covers: the confirmed cart, the services staged for
         * this appointment, and the one being configured right now.
         */
        _anyPriceVaries() {
            if ((this.bookingCart || []).some((item) => this._itemPriceVaries(item))) return true;
            if ((this.pendingServices || []).some((s) => this._priceVaries(s.service, s.options))) return true;
            if (this.selectedService) return this._priceVaries(this.selectedService, this.selectedOptions);
            return false;
        },

        /**
         * The one sentence that makes "+" mean something. Rendered under a
         * total, never beside a single row - repeating it per line would be
         * noise, and the row already carries the option's own "Price varies".
         */
        _variesNoteHtml(varies) {
            if (!varies) return '';
            return '<div class="sbs-price-varies-note" style="font-size:12px;line-height:1.45;color:var(--sbs-muted,#6b7280);margin-top:6px;">'
                + this._esc(__('Starting price. Final pricing may vary based on shape, length, design, and other add-ons. We’ll always confirm the price with you before proceeding.'))
                + '</div>';
        },

        _optionsPrice(service, options) {
            const opts = options || [];
            const base = (service && service.price) || 0;
            if (opts.length === 0) return base;
            const mainOpt   = opts.find(o => !o.is_addon);
            const addonOpts = opts.filter(o => o.is_addon);
            const hasModifiers = opts.some(o => typeof o.price_modifier === 'number' && !isNaN(o.price_modifier));
            if (!hasModifiers) {
                // Fallback for any option objects that predate the price_modifier field
                // (shouldn't normally happen, but avoids a hard crash).
                return Math.max(...opts.map(o => o.price || 0));
            }
            const mainPrice   = mainOpt ? (base + (mainOpt.price_modifier || 0)) : base;
            const addonExtra  = addonOpts.reduce((sum, o) => sum + (o.price_modifier || 0), 0);
            return mainPrice + addonExtra;
        },

        getItemDuration(item) {
            // Multi-service appointment: sum all durations
            const services = item.services || [{ service: item.service, options: item.options || [], staff: item.staff || null }];
            return services.reduce((total, s) => {
                return total + this._serviceDuration(s);
            }, 0);
        },

        // Show a green banner at the top of Step 1 indicating who we are selecting for
        _showGuestPickBanner(label) {
            const self = this;
            // Remove any existing banner first (prevent duplicates)
            $('#sbs-guest-pick-banner').remove();
            const $banner = $(`
                <div id="sbs-guest-pick-banner" class="sbs-guest-pick-banner" style="
                    background:#f0fdf4;border:1.5px solid #16a34a;border-radius:12px;
                    padding:14px 16px;margin:0 0 18px;box-sizing:border-box;min-height:68px;overflow:visible;
                    display:flex;align-items:center;justify-content:space-between;line-height:1.3;">
                    <span style="font-size:14px;font-weight:600;color:#16a34a;">
                        &#128101; ${__('Selecting service for')} <strong>${label}</strong>
                    </span>
                    <button type="button" id="sbs-guest-banner-cancel" style="
                        background:none;border:none;color:#6b7280;font-size:13px;cursor:pointer;">
                        ${__('Cancel')}
                    </button>
                </div>
            `);
            // Prepend immediately - guard against double-fire by checking if already present
            if (!$('#sbs-guest-pick-banner').length) {
                $('.sbs-step-1').prepend($banner);
            }
            $('#sbs-guest-banner-cancel').on('click', function() {
                $('#sbs-guest-pick-banner').remove();
                self._nextGuestLabel = null;
                self._guestCount = Math.max(0, self._guestCount - 1);
                self._saveSession();
            });
        },

        // Fetch staff for a service (with cache) - used for inline dropdown
        _fetchStaffForService(serviceId, cb) {
            if (this._staffCache[this._staffCacheKey(serviceId)] && this._staffCache[this._staffCacheKey(serviceId)].length > 0) {
                cb(this._staffCache[this._staffCacheKey(serviceId)]);
                return;
            }
            const preloaded = this._getPreloadedServiceStaff(serviceId);
            if (preloaded && Array.isArray(preloaded.staff) && preloaded.staff.length > 0) {
                this._staffCache[this._staffCacheKey(serviceId)] = preloaded.staff;
                cb(preloaded.staff);
                return;
            }
            const self = this;
            $.ajax({
                url: yatoonData.ajax_url, type: 'POST', dataType: 'json', timeout: 30000,
                data: { action: 'yatoon_get_available_staff', nonce: yatoonData.nonce, service_id: serviceId },
                success: function(r) {
                    if (r && r.success && r.data && Array.isArray(r.data.staff)) {
                        self._staffCache[self._staffCacheKey(serviceId)] = r.data.staff;
                        cb(r.data.staff);
                    } else { self._staffCache[self._staffCacheKey(serviceId)] = []; cb([]); }
                },
                error: function() { self._staffCache[self._staffCacheKey(serviceId)] = []; cb([]); }
            });
        },

        // Build an inline staff <select> for a service entry
        _buildStaffSelect(svcEntry, pendingIdx) {
            const self = this;
            const svcId = svcEntry.service ? svcEntry.service.id : null;
            const current = svcEntry.staff;
            const rawCached = svcId ? (self._staffCache[self._staffCacheKey(svcId)] || null) : null;
            const cached = rawCached ? self._filterGenderStaff(rawCached, self._genderPreferenceFor(svcEntry)) : null;

            if (!cached) {
                // Fetch async and re-render summary/cart when done
                if (svcId) {
                    self._fetchStaffForService(svcId, function() {
                        self.updateSummary();
                        self.renderCart();
                        if (self.currentStep === 4) self._showPendingServicesSummary();
                    });
                }
                const n = current ? self.getFirstName(current.name) : 'Any';
                return `<span style="color:#6b7280;font-size:12px;">&#128100; ${self._esc(n)}</span>`;
            }

            if (cached.length <= 1) {
                const n = current ? self.getFirstName(current.name) : 'Any';
                return `<span style="color:#6b7280;font-size:12px;">&#128100; ${self._esc(n)}</span>`;
            }

            // -- Time-aware staff conflict detection ------------------------
            // Guests run in PARALLEL (they all start at the same appointment time),
            // while each guest's own services run sequentially one after another.
            // So the correct window for THIS service is its offset within its own
            // guest's timeline, and it can conflict with ANY guest's services that
            // overlap that same real-time window (not just services listed earlier).
            const myIdx = self.pendingServices.indexOf(svcEntry);
            const offsetsAll = self._serviceOffsetsByGuest(self.pendingServices);
            const myStart = myIdx >= 0 ? offsetsAll[myIdx] : self._nextOffsetForGuest(svcEntry.guestLabel);
            const myDur   = self._serviceDuration(svcEntry);
            const myEnd   = myStart + myDur;

            // Staff is busy if another guest's (or my own other) service overlaps [myStart, myEnd)
            const busyIds = self._computeBusyStaffIds(myStart, myEnd, svcEntry);

            const opts = cached.map(function(rawStaff) {
                const st = Object.assign({}, rawStaff);
                if (Number(st.id) === 0) {
                    st.name = self._genderAnyName(self._genderPreferenceFor(svcEntry));
                    const range = self._serviceDurationRange(Object.assign({}, svcEntry, { staff: st }));
                    const catalog = self._serviceCatalogDuration(svcEntry);
                    st.default_duration_minutes = Number(svcEntry.service.duration) || catalog;
                    st.duration_minutes = st.default_duration_minutes + range[1] - catalog;
                    st.duration_min_minutes = range[0];
                    st.duration_max_minutes = range[1];
                    st.option_durations = {};
                }
                const sel     = current && String(st.id) === String(current.id) ? ' selected' : '';
                const isBusy  = st.id > 0 && busyIds.has(String(st.id));
                const dis     = isBusy ? ' disabled' : '';
                const sty     = isBusy ? ' style="color:#d1d5db;"' : '';
                const sfx     = isBusy ? ' (' + self._esc(__('Busy')) + ')' : '';
                return `<option value="${st.id}" data-name="${self._esc(st.name)}" data-duration-minutes="${parseInt(st.duration_minutes) || 0}" data-duration-min-minutes="${parseInt(st.duration_min_minutes) || 0}" data-duration-max-minutes="${parseInt(st.duration_max_minutes) || 0}" data-default-duration-minutes="${parseInt(st.default_duration_minutes) || 0}" data-option-durations="${encodeURIComponent(JSON.stringify(st.option_durations || {}))}" data-price-override="${st.price_override === null || typeof st.price_override === 'undefined' ? '' : Number(st.price_override)}"${sel}${dis}${sty}>${self._esc(self.getFirstName(st.name))}${sfx}</option>`;
            }).join('');

            return `<select class="sbs-inline-staff-sel"
                title="${__('Change staff')}" aria-label="${__('Change staff for this service')}"
                data-svc-id="${svcId}"
                data-pending-idx="${typeof pendingIdx === 'number' ? pendingIdx : ''}">${opts}</select>`;
        },

        // Show a compact summary of pending services above the calendar in step 4
        _showPendingServicesSummary() {
            if (!this.pendingServices.length) return;

            // Build one row per service with Edit + Remove buttons
            const self = this;
            const totalServices = this.pendingServices.length;
            // Count services per person so UP/DOWN only appear when a person has 2+ services
            const personServiceCount = {};
            this.pendingServices.forEach(s => {
                const lbl = s.guestLabel || 'Me';
                personServiceCount[lbl] = (personServiceCount[lbl] || 0) + 1;
            });
            // Group display by person: Me first, then guests in order of first appearance
            // Each entry keeps its original idx so Edit/Remove/UP/DOWN still work correctly
            const personOrder2 = [];
            this.pendingServices.forEach((s) => {
                const lbl = s.guestLabel || 'Me';
                if (!personOrder2.includes(lbl)) personOrder2.push(lbl);
            });
            const hasMultiplePeople = personOrder2.some(lbl => lbl !== 'Me');
            const displayOrder = [];
            personOrder2.forEach(lbl => {
                this.pendingServices.forEach((s, idx) => {
                    if ((s.guestLabel || 'Me') === lbl) displayOrder.push({ s, idx });
                });
            });
            const lines = displayOrder.map(({ s, idx }) => {
                const svcName   = this._svcDisplayLabelHtml(s.service, s.options);
                // FIX: hide option names that duplicate the service name or category name (e.g. "Custom Design / Nail Art + Custom Design / Nail Art")
                const _filteredOpts = this._filterOptNames(s.options, s.service);
                const optName   = ''; // Now handled inside _svcDisplayLabel
                const staffName = s.staff ? '&middot; ' + this._esc(this.getFirstName(s.staff.name)) : '';
                const staffSelectHtml = this._buildStaffSelect(s, idx);
                // Duration = main option (single-select) duration + add-on durations
                // If no options, use service base duration
                const _mainOpts  = s.options.filter(o => !o.is_addon);
                const _addonOpts = s.options.filter(o => o.is_addon);
                const _mainDur   = _mainOpts.length > 0
                    ? Math.max(..._mainOpts.map(o => o.duration || 0))
                    : (s.service.duration || 0);
                const _addonDur  = _addonOpts.reduce((d, o) => d + (o.duration || 0), 0);
                const dur        = this._formatDurationRange(this._serviceDurationRange(s));
                const price     = this._optionsPrice(s.service, s.options);

                // Order buttons only shown when this person has 2+ services.
                const personLbl = s.guestLabel || 'Me';
                const personCount = personServiceCount[personLbl] || 1;
                const upBtn   = (idx > 0 && personCount > 1 && (this.pendingServices[idx-1].guestLabel || 'Me') === personLbl)
                    ? `<button type="button" class="sbs-banner-move-up" data-idx="${idx}"
                            title="${__('Move this service earlier')}" aria-label="${__('Move this service earlier')}">&uarr;</button>`
                    : '';
                const downBtn = (idx < totalServices - 1 && personCount > 1 && (this.pendingServices[idx+1].guestLabel || 'Me') === personLbl)
                    ? `<button type="button" class="sbs-banner-move-down" data-idx="${idx}"
                            title="${__('Move this service later')}" aria-label="${__('Move this service later')}">&darr;</button>`
                    : '';

                let orderLabel = '';
                if (!hasMultiplePeople && totalServices > 1) {
                    const samePersonBefore = this.pendingServices.slice(0, idx).filter(ps => (ps.guestLabel || 'Me') === personLbl);
                    const prevDur = samePersonBefore.reduce((sum, ps) => sum + this._serviceDuration(ps), 0);
                    const serviceNo = samePersonBefore.length + 1;
                    orderLabel = `<span class="sbs-banner-order" aria-label="Service ${serviceNo}">${serviceNo}</span>`;
                }

                const guestBadge = s.guestLabel && s.guestLabel !== 'Me'
                    ? `<span style="display:inline-block;background:#dcfce7;color:#16a34a;border-radius:4px;font-size:10px;font-weight:700;padding:1px 5px;margin-right:4px;">${this._esc(this._displayGuestLabel(s.guestLabel))}</span>`
                    : (s.guestLabel === 'Me' && totalServices > 1
                        ? `<span style="display:inline-block;background:#dbeafe;color:#1d4ed8;border-radius:4px;font-size:10px;font-weight:700;padding:1px 5px;margin-right:4px;">Me</span>`
                        : '');
                const guestSep = guestBadge ? `<span style="color:#9ca3af;margin-right:4px;">-</span>` : '';
                return `<div class="sbs-banner-service-row" data-idx="${idx}">
                    <div class="sbs-banner-service-main">
                        <div class="sbs-banner-service-name">${guestBadge}${guestSep}${orderLabel}${svcName}${optName}</div>
                        <div class="sbs-banner-service-meta">${staffSelectHtml}<span>${dur} ${__('min')}</span><span>${ysMoneyFrom(price, this._priceVaries(s.service, s.options))}</span></div>
                    </div>
                    <div class="sbs-banner-service-actions">
                        ${upBtn}${downBtn}
                        <button type="button" class="sbs-banner-edit-btn" data-idx="${idx}"
                                aria-label="${__('Edit this service')}">${__('Edit')}</button>
                        <button type="button" class="sbs-banner-remove-btn" data-idx="${idx}"
                                aria-label="${__('Remove this service')}">${__('Remove')}</button>
                    </div>
                </div>`;
            }).join('');

            const total = this._formatDurationRange(this._appointmentDurationRange(this.pendingServices));

            // Group services by person label
                const personGroups = {};
                const personOrder  = [];
                self.pendingServices.forEach(function(s) {
                const lbl = s.guestLabel || 'Me';
                if (!personGroups[lbl]) { personGroups[lbl] = []; personOrder.push(lbl); }
                personGroups[lbl].push(s);
            });
            const existing = $('#sbs-pending-services-banner');
            const expanded = existing.find('.sbs-banner-details').length
                ? existing.find('.sbs-banner-details').prop('open')
                : !window.matchMedia('(max-width: 782px)').matches;
            const serviceCountText = (totalServices === 1 ? __('%s service') : __('%s services')).replace('%s', totalServices);
            const previewNames = this.pendingServices.map(s => (s.service && s.service.name) || __('Service')).join(', ');
            const staffNames = [...new Set(this.pendingServices.map(s => s.staff && Number(s.staff.id) !== 0
                ? this.getFirstName(s.staff.name) : this._genderAnyName('any')))];
            const compactMeta = `${total} ${__('min')} · ${staffNames.join(', ')}`;

            const html = `<section id="sbs-pending-services-banner" aria-labelledby="sbs-pending-services-title">
                <details class="sbs-banner-details"${expanded ? ' open' : ''}>
                <summary class="sbs-banner-heading" aria-label="${this._esc(__('View or edit services'))}">
                    <strong id="sbs-pending-services-title">${this._esc(__('Your appointment'))}</strong>
                    <span class="sbs-banner-service-count">${this._esc(serviceCountText)}</span>
                    <span class="sbs-banner-preview">${this._esc(previewNames)}</span>
                    <span class="sbs-banner-compact-meta">${this._esc(compactMeta)}</span>
                    <span class="sbs-banner-disclosure-label">${this._esc(__('Edit'))}<span class="sbs-banner-chevron" aria-hidden="true"></span></span>
                </summary>
                <div id="sbs-banner-rows">${lines}</div>
                </details>
                <div class="sbs-banner-add-actions">
                    ${personOrder.map(lbl => {
                        const displayName = this._displayGuestLabel(lbl);
                        const addForPrefix = (yatoonData.btnLabels && yatoonData.btnLabels.add_for_person) || __('Add service for');
                        const isDefaultPrefix = ['add service for', '+ add service for'].includes(String(addForPrefix).trim().toLowerCase());
                        const addForLabel = isDefaultPrefix ? __('Add service for %s').replace('%s', displayName) : `${addForPrefix} ${displayName}`;
                        return `<button type="button" class="sbs-add-service-for-person sbs-btn sbs-btn-add-more-banner sbs-add-service-to-appt" data-person-label="${this._esc(lbl)}">${this._esc(addForLabel)}</button>`;
                    }).join('')}
                    <button type="button" id="sbs-banner-add-guest" class="sbs-btn"
                        >${this._esc((yatoonData.btnLabels && yatoonData.btnLabels.add_guest) || __('Add guest together'))}
                    </button>
                </div>
            </section>`;
            if (existing.length) existing.replaceWith(html);
            else $('.sbs-step-4 h2').after(html);

            // Rebind banner Edit / Remove (use document delegation to survive re-renders)
            $(document).off('click.bannerEdit').on('click.bannerEdit', '.sbs-banner-edit-btn', function() {
                const idx = parseInt($(this).data('idx'));
                self._editPendingService(idx);
            });
            $(document).off('click.bannerRemove').on('click.bannerRemove', '.sbs-banner-remove-btn', function() {
                const idx = parseInt($(this).data('idx'));
                self._removePendingService(idx);
            });
            $(document).off('change.bannerInlineStaff').on('change.bannerInlineStaff', '#sbs-pending-services-banner .sbs-inline-staff-sel', function() {
                const idx     = parseInt($(this).data('pending-idx'));
                const newId   = parseInt($(this).val());
                const newName = $(this).find('option:selected').data('name');
                const newDuration = parseInt($(this).find('option:selected').attr('data-duration-minutes'), 10) || 0;
                const newDurationMin = parseInt($(this).find('option:selected').attr('data-duration-min-minutes'), 10) || 0;
                const newDurationMax = parseInt($(this).find('option:selected').attr('data-duration-max-minutes'), 10) || 0;
                const newDefaultDuration = parseInt($(this).find('option:selected').attr('data-default-duration-minutes'), 10) || 0;
                let newOptionDurations = {};
                try { newOptionDurations = JSON.parse(decodeURIComponent($(this).find('option:selected').attr('data-option-durations') || '%7B%7D')); }
                catch (e) { newOptionDurations = {}; }
                const newPriceOverride = $(this).find('option:selected').attr('data-price-override');
                if (!Number.isNaN(idx) && self.pendingServices[idx]) {
                    self.pendingServices[idx].staff = {
                        id: newId,
                        name: newName,
                        duration_minutes: newDuration,
                        duration_min_minutes: newDurationMin,
                        duration_max_minutes: newDurationMax,
                        default_duration_minutes: newDefaultDuration,
                        option_durations: newOptionDurations,
                        price_override: newPriceOverride === '' || typeof newPriceOverride === 'undefined' ? null : Number(newPriceOverride)
                    };
                    self.selectedDateTime = null;
                    $('#sbs-selected-start-at').val('');
                    $('.sbs-time-slot').removeClass('selected').attr('aria-pressed', 'false');
                    self._saveSession();
                    self.updateSummary();
                    self._showPendingServicesSummary();
                    // 4.6.2: a different staff member has a different calendar,
                    // so the whole visible range's density is now wrong. Same
                    // dates, new answer -> force.
                    if (self.currentStep === 4) self.loadAvailabilityDensity(true);
                    const selDate = $('.sbs-day-button.selected').data('date');
                    if (selDate && self.currentStep === 4) {
                        self.loadAvailableTimes(selDate);
                    }
                }
            });

            // -- Move service UP in pendingServices (swap with previous) --------
            $(document).off('click.bannerMoveUp').on('click.bannerMoveUp', '.sbs-banner-move-up', function() {
                const idx = parseInt($(this).data('idx'));
                if (idx <= 0 || idx >= self.pendingServices.length) return;
                // Swap idx and idx-1
                [self.pendingServices[idx - 1], self.pendingServices[idx]] =
                    [self.pendingServices[idx], self.pendingServices[idx - 1]];
                self._saveSession();
                self._showPendingServicesSummary();
                // Reload times for the new order
                const selDate = $('.sbs-day-button.selected').data('date');
                if (selDate) self.loadAvailableTimes(selDate);
            });

            // -- Move service DOWN in pendingServices (swap with next) ----------
            $(document).off('click.bannerMoveDown').on('click.bannerMoveDown', '.sbs-banner-move-down', function() {
                const idx = parseInt($(this).data('idx'));
                if (idx < 0 || idx >= self.pendingServices.length - 1) return;
                // Swap idx and idx+1
                [self.pendingServices[idx], self.pendingServices[idx + 1]] =
                    [self.pendingServices[idx + 1], self.pendingServices[idx]];
                self._saveSession();
                self._showPendingServicesSummary();
                // Reload times for the new order
                const selDate = $('.sbs-day-button.selected').data('date');
                if (selDate) self.loadAvailableTimes(selDate);
            });

            // Sync right-side summary + mobile cart bar
            this.updateSummary();
        },

        /**
         * Show the tax line and the amount actually payable.
         *
         * FIX (4.4.3): the summary printed the configured service price and
         * stopped there. With tax-exclusive pricing the server adds tax when
         * the booking is written, so the customer confirmed one number and was
         * charged a larger one -- under a panel that promises "Review your
         * total before confirming".
         *
         * Mirrors YATOON_Tax::breakdown() exactly, including rounding once at
         * the end, so the figure shown here matches the row the server stores.
         * The server remains authoritative; this is display only.
         *
         * @param {number} netOrGross Sum of configured service prices.
         */
        /**
         * Tax line HTML and the payable total for a given net/gross figure.
         *
         * Single source of truth for the summary panel, which is rendered from
         * THREE different places (updateSummary plus two full-panel rebuilds).
         * Duplicating the arithmetic per renderer is how the panel came to
         * disagree with the server in the first place.
         *
         * @param {number} netOrGross Sum of configured service prices.
         * @returns {{row: string, total: number, hasTax: boolean}}
         */
        /**
         * The "due now" row under the summary total, or '' when there is no
         * deposit to declare.
         *
         * 4.6.2: this is deliberately rendered next to the total rather than on
         * the individual service cards. In percent mode the deposit is a share
         * of the whole order, so a per-card figure would be wrong the moment a
         * second service is added - and a number that changes when you are not
         * looking at it is worse than no number. The cards say a deposit
         * applies; the summary, where the total actually exists, says how much.
         *
         * @param {number} total Order total in major units.
         * @returns {string} HTML row, or ''.
         */
        _depositRowHtml(total) {
            const due = (typeof ysCalcDeposit === 'function') ? ysCalcDeposit(total) : 0;
            if (!due || due <= 0) return '';
            const label = yatoonData.nativePaymentMode === 'full'
                ? __('Full payment due now')
                : (yatoonData.depositType === 'percent')
                /* translators: %s is a percentage, e.g. 20 */
                ? __('Deposit due now (%s%)').replace('%s', String(Number(yatoonData.depositAmount)))
                : __('Deposit due now');
            return `
                    <div class="sbs-summary-item sbs-summary-deposit" style="margin-top:6px;">
                        <span style="font-size:13px;color:var(--sbs-muted,#6b7280);">${label}</span>
                        <span style="font-size:14px;font-weight:700;">${ysFormatMoney(due)}</span>
                    </div>`;
        },

        _taxParts(netOrGross) {
            const cfg = (typeof yatoonData !== 'undefined' && yatoonData && yatoonData.tax) ? yatoonData.tax : null;

            // wp_localize_script() stringifies scalars, so coerce rather than
            // type-check (see ysSiteNow for the same trap).
            const enabled = !!(cfg && (cfg.enabled === true || cfg.enabled === '1' || cfg.enabled === 1));
            const defaultRate = cfg ? parseFloat(cfg.rate) : 0;
            const inclusive = !!(cfg && (cfg.inclusive === true || cfg.inclusive === '1' || cfg.inclusive === 1));

            if (!netOrGross || !enabled || !isFinite(defaultRate)) {
                return { row: '', total: netOrGross || 0, hasTax: false, label: '', amount: 0, net: netOrGross || 0 };
            }

            // Build service lines so per-service overrides (including an
            // explicit zero rate) use the same parent-service rate as PHP.
            const lines = [];
            const addService = (service, options) => {
                if (!service) return;
                const amount = this._optionsPrice(service, options || []);
                if (amount > 0) lines.push({
                    amount: amount,
                    rate: service.taxRate === null || service.taxRate === undefined || isNaN(service.taxRate)
                        ? defaultRate : Number(service.taxRate)
                });
            };
            (this.bookingCart || []).forEach(item => {
                if (item.services && item.services.length) item.services.forEach(s => addService(s.service, s.options));
                else addService(item.service, item.options);
            });
            if (!lines.length) (this.pendingServices || []).forEach(s => addService(s.service, s.options));
            if (!lines.length) addService(this.selectedService, this.selectedOptions);

            const lineBase = lines.reduce((sum, line) => sum + line.amount, 0);
            const scale = lineBase > 0 ? netOrGross / lineBase : 1;
            if (!lines.length) lines.push({ amount: netOrGross, rate: defaultRate });

            let net = 0, tax = 0, gross = 0;
            const usedRates = [];
            lines.forEach(line => {
                const amount = line.amount * scale;
                const rate = Math.max(0, Math.min(100, Number(line.rate) || 0));
                if (usedRates.indexOf(rate) === -1) usedRates.push(rate);
                if (inclusive) {
                    const lineNet = rate > 0 ? amount / (1 + rate / 100) : amount;
                    net += lineNet;
                    tax += amount - lineNet;
                    gross += amount;
                } else {
                    net += amount;
                    tax += amount * (rate / 100);
                    gross += amount * (1 + rate / 100);
                }
            });
            if (tax <= 0) {
                return { row: '', total: Math.round(gross * 100) / 100, hasTax: false, label: '', amount: 0, net: Math.round(net * 100) / 100 };
            }
            // Round once, at the end - same as YATOON_Tax::breakdown().
            tax   = Math.round(tax * 100) / 100;
            gross = Math.round(gross * 100) / 100;

            const label  = this._esc(cfg.label || 'Tax');
            const pretty = usedRates.length === 1 ? String(usedRates[0]).replace(/\.0+$/, '') + '%' : 'mixed rates';
            const text   = inclusive ? (__('Includes') + ' ' + label + ' (' + pretty + ')')
                                     : (label + ' (' + pretty + ')');

            return {
                row: '<div class="sbs-summary-item" id="sbs-summary-row-tax">' +
                     '<span id="sbs-summary-tax-label" style="font-size:13px;color:#6b7280;">' + text + '</span>' +
                     '<span id="sbs-summary-tax-amount" style="font-size:13px;color:#6b7280;">' + ysFormatMoney(tax) + '</span>' +
                     '</div>',
                total: gross,
                hasTax: true,
                // Raw parts, so callers that cannot reuse `row` (it carries IDs
                // that must stay unique on the page) can build their own markup.
                label: text,
                amount: tax,
                net: Math.round(net * 100) / 100
            };
        },

        /**
         * Format an absolute instant as a wall-clock time in the SALON's zone.
         *
         * FIX (4.4.3): the confirmation screen used
         *     new Date(start_at).toLocaleTimeString(...)
         * where start_at is the server's UTC "...Z" string, and
         * toLocaleTimeString renders in the VISITOR's timezone. A 2:00 PM
         * appointment at a UTC+8 salon was confirmed to a US visitor as
         * "2:00 AM" -- the wrong time on the one screen customers keep.
         * Same root cause as the slot-grouping bug.
         *
         * @param {Date} d
         * @returns {string}
         */
        _siteFmtTime(d) {
            if (!d || isNaN(d.getTime())) return '';
            const zone = (typeof yatoonData !== 'undefined' && yatoonData) ? String(yatoonData.siteTimezone || '') : '';
            if (zone && zone.indexOf('/') !== -1 && typeof Intl !== 'undefined' && Intl.DateTimeFormat) {
                try {
                    // 4.6.2: was pinned to 'en-US' with hour12:true, which forced
                    // an American 12-hour clock on every visitor -- a German or
                    // Japanese customer read "2:00 PM" where their whole locale
                    // uses "14:00". The rest of this file already passes
                    // the selected customer locale; use that preference here too.
                    // The timeZone stays pinned to the salon, which is the part
                    // that actually had to be forced. hour12 is dropped too so
                    // the locale picks its own clock convention.
                    //
                    // The old comment justified 'en-US' by "the server sends an
                    // ASCII 12-hour start label, so the end must match it". That
                    // is now handled at the only place it mattered
                    // (_formatItemTimeRange), which formats BOTH ends through
                    // this method instead of pairing a server label with a
                    // locally formatted one.
                    return new Intl.DateTimeFormat((window.yatoonData && yatoonData.customerLocale) || undefined, {
                        timeZone: zone,
                        hour: 'numeric',
                        minute: '2-digit'
                    }).format(d);
                } catch (e) {
                    // Raw UTC offsets are not valid Intl timeZone values; use
                    // the server supplied offset fallback below for those sites.
                }
            }
            const raw = (typeof yatoonData !== 'undefined' && yatoonData) ? yatoonData.siteUtcOffsetMin : null;
            let shifted = d;
            if (raw !== null && raw !== undefined && raw !== '') {
                const off = Number(raw);
                if (isFinite(off) && off >= -840 && off <= 840) {
                    shifted = new Date(d.getTime() + (off + d.getTimezoneOffset()) * 60000);
                }
            }
            // 4.6.2: same change as the Intl branch above -- the raw-UTC-offset
            // fallback path was also hardcoded to the US 12-hour clock.
            return shifted.toLocaleTimeString((window.yatoonData && yatoonData.customerLocale) || undefined, { hour: 'numeric', minute: '2-digit' });
        },

        /**
         * DOM-updating variant used by updateSummary().
         *
         * @param {number} netOrGross
         */
        _renderSummaryTax(netOrGross) {
            const parts = this._taxParts(netOrGross);
            $('#sbs-summary-row-tax').remove();
            if (parts.hasTax) {
                $('#sbs-summary-row-total').before(parts.row);
            }
            $('#sbs-summary-total').text(netOrGross ? ysMoneyFrom(parts.total, this._anyPriceVaries()) : '-');
        },
        
        // FIX: handle summary sidebar remove (X) buttons
        _handleSummaryRemove(action) {
            if (action === 'service') {
                this.selectedService = null;
                this.selectedCategory = null;
                this.selectedOptions = [];
                this.selectedStaff = null;
                this.selectedDateTime = null;
                $('#sbs-selected-service-id, #sbs-selected-staff-id, #sbs-selected-start-at, #sbs-selected-options').val('');
                $('.sbs-service-item, .sbs-service-card').removeClass('selected');
                this._saveSession();
                this.goToStep(1);
            } else if (action === 'options') {
                this.selectedOptions = [];
                $('#sbs-selected-options').val('');
                this.updateSummary();
            } else if (action === 'staff') {
                this.selectedStaff = null;
                this.selectedDateTime = null;
                this.goToStep(3);
                this.loadAvailableStaff();
            } else if (action === 'datetime') {
                this.selectedDateTime = null;
                $('#sbs-selected-start-at').val('');
                this.goToStep(4);
            }
        },

        _enterServiceSelection(personLabel, scrollToTop = true) {
            this._nextGuestLabel = personLabel || null;
            this._abortLookupRequests();
            this._hardUnlockBookingSurface();
            $('.sbs-service-item, .sbs-service-card').removeClass('selected');
            this.selectedService  = null;
            this.selectedCategory = null;
            this.selectedOptions  = [];
            this.selectedStaff    = null;
            this.selectedDateTime = null;
            $('#sbs-selected-service-id, #sbs-selected-staff-id, #sbs-selected-start-at, #sbs-selected-options').val('');
            this.currentStep = 1;
            this._saveSession();
            this.goToStep(1, scrollToTop);
            if (this._nextGuestLabel && this._nextGuestLabel !== 'Me') {
                this._showGuestPickBanner(this._nextGuestLabel);
            } else if (this.pendingServices && this.pendingServices.length > 0) {
                // Already have services (e.g. adding more for Me) - show Me banner
                this._showMeBanner(personLabel || 'Me');
            } else {
                $('#sbs-guest-pick-banner').remove();
            }
            // Hide the appointment-type selector once user is actively adding services
            // (i.e. has pending services already, or is adding for a specific person)
            const hasPending = this.pendingServices && this.pendingServices.length > 0;
            const isAddingForPerson = !!this._nextGuestLabel;
            if (hasPending || isAddingForPerson) {
                $('#sbs-appt-type-wrap').hide();
            } else {
                $('#sbs-appt-type-wrap').show();
            }
            this.updateSummary();
            this._updateMobileCartBar();
            setTimeout(() => this._hardUnlockBookingSurface(), 0);
            setTimeout(() => this._hardUnlockBookingSurface(), 180);
        },

        _showMeBanner(label) {
            const self = this;
            $('#sbs-guest-pick-banner').remove();
            const displayLabel = label === 'Me' ? 'yourself' : label;
            const $banner = $(`
                <div id="sbs-guest-pick-banner" class="sbs-guest-pick-banner" style="
                    background:#eff6ff;border:1.5px solid #3b82f6;border-radius:12px;
                    padding:14px 16px;margin:0 0 18px;box-sizing:border-box;min-height:68px;overflow:visible;
                    display:flex;align-items:center;justify-content:space-between;line-height:1.3;">
                    <span style="font-size:14px;font-weight:600;color:#1d4ed8;">
                        &#128100; Adding service for <strong>${displayLabel}</strong>
                    </span>
                    <button type="button" id="sbs-guest-banner-cancel" style="
                        background:none;border:none;color:#6b7280;font-size:13px;cursor:pointer;">
                        Cancel
                    </button>
                </div>
            `);
            // Prepend immediately - guard against double-fire
            if (!$('#sbs-guest-pick-banner').length) {
                $('.sbs-step-1').prepend($banner);
            }
            $('#sbs-guest-banner-cancel').on('click', function() {
                $('#sbs-guest-pick-banner').remove();
                self._nextGuestLabel = null;
                self._saveSession();
            });
        },

        /**
         * 4.6.2: single exit point for the duplicate-service dialog.
         *
         * Every close path previously just did $('#sbs-dup-overlay').remove(),
         * which now has to be paired with releasing the focus trap - otherwise
         * the document-level Tab/Escape handler would survive the dialog and
         * keep swallowing keystrokes for the rest of the session.
         *
         * @param {boolean} restoreFocus Pass false when the caller is about to
         *                               navigate away from the opener anyway.
         */
        _closeDupDialog(restoreFocus) {
            $('#sbs-dup-overlay').remove();
            const release = this._dupDialogRelease;
            this._dupDialogRelease = null;
            if (typeof release !== 'function') return;
            if (restoreFocus === false) {
                // Drop the key handler without moving focus.
                $(document).off('keydown.ysFocusTrap');
                return;
            }
            release();
        },

        _hardUnlockBookingSurface() {
            // 4.6.2: release the dup-dialog focus trap too. This method is the
            // "get me out of any stuck modal state" hatch, and a leaked trap is
            // exactly the kind of stuck state it exists to clear.
            this._closeDupDialog(false);
            $('#sbs-add-more-overlay, #sbs-dup-overlay, #sbs-confirm-overlay').remove();
            $('#sbs-drawer-backdrop').removeClass('open').css('display', '');
            $('#sbs-mobile-drawer').removeClass('open').css('display', 'none');
            $('#sbs-cat-more-dropdown').removeClass('open').css({ top: '', left: '', width: '' });
            const $moreButton = $('#sbs-cat-more-btn');
            $moreButton.text(($moreButton.attr('data-selected-label') || 'More') + ' ⌄').attr('aria-expanded', 'false');
            $('.sbs-form-step').css('pointer-events', '');
            $('body, html, .sbs-booking-container, .sbs-form-step, .sbs-services-list').css('pointer-events', '');
        },

        _backFromTimeToStaff() {
            this.selectedDateTime = null;
            $('#sbs-selected-start-at').val('');

            if (this.pendingServices.length > 0) {
                const current = this.pendingServices.pop();
                this.selectedService = current.service ? { ...current.service } : null;
                this.selectedOptions = current.options ? [...current.options] : [];
                this.selectedStaff = current.staff ? { ...current.staff } : null;
                this.designUploadAttachmentId = parseInt(current.designAttachmentId || 0, 10) || 0;
                this.designUploadToken = String(current.designUploadToken || '');
                this.designUploadImageUrl = String(current.designImageUrl || '');
                this.designUploadFileName = String(current.designFileName || '');
                this._nextGuestLabel = current.guestLabel && current.guestLabel !== 'Me' ? current.guestLabel : null;
                if (this.selectedService) $('#sbs-selected-service-id').val(this.selectedService.id);
                if (this.selectedStaff) $('#sbs-selected-staff-id').val(this.selectedStaff.id);
                $('#sbs-selected-options').val(JSON.stringify(this.selectedOptions.map(o => o.id)));
            }

            if (!this.selectedService) return false;

            this._saveSession();
            this.updateSummary();
            this.goToStep(3);
            this.loadAvailableStaff();
            return true;
        },

        _selectStaffCard($card) {
            if (!$card || !$card.length) return;
            $('.sbs-staff-card').removeClass('selected').attr('aria-pressed', 'false');
            $card.addClass('selected').attr('aria-pressed', 'true');
            this.selectedStaff = {
                gender_preference: this._currentGenderPreference(),
                id:   $card.data('staff-id'),
                name: $card.data('staff-name'),
                duration_minutes: parseInt($card.attr('data-duration-minutes'), 10) || 0,
                duration_min_minutes: parseInt($card.attr('data-duration-min-minutes'), 10) || 0,
                duration_max_minutes: parseInt($card.attr('data-duration-max-minutes'), 10) || 0,
                default_duration_minutes: parseInt($card.attr('data-default-duration-minutes'), 10) || 0,
                option_durations: (() => {
                    try { return JSON.parse(decodeURIComponent($card.attr('data-option-durations') || '%7B%7D')); }
                    catch (e) { return {}; }
                })(),
                price_override: $card.attr('data-price-override') === '' || typeof $card.attr('data-price-override') === 'undefined'
                    ? null
                    : Number($card.attr('data-price-override'))
            };
            this._applyStaffPrice();
            $('#sbs-selected-staff-id').val(this.selectedStaff.id);
            this.updateSummary();
            this._updateMobileCartBar();
            this._saveSession();
        },

        _applyStaffPrice() {
            if (!this.selectedService) return;
            if (typeof this.selectedService._basePrice === 'undefined') {
                this.selectedService._basePrice = Number(this.selectedService.price || 0);
            }
            const override = this.selectedStaff && this.selectedStaff.price_override;
            this.selectedService.price = override !== null && typeof override !== 'undefined' && !Number.isNaN(Number(override))
                ? Number(override)
                : Number(this.selectedService._basePrice || 0);
        },

        _commitSelectedStaff() {
            if (this._blockWhileDesignUploadInProgress()) return;
            if (!this.selectedService) {
                if (this.pendingServices.length > 0) {
                    this.goToStep(4, true);
                    return;
                }
                this._showToast(__('Please choose a service first.'), 'error');
                this.goToStep(1, true);
                return;
            }

            if (!this.selectedStaff) {
                const $selected = $('.sbs-staff-card.selected').first();
                if ($selected.length) {
                    this._selectStaffCard($selected);
                } else {
                    this._showToast(__('Please choose a staff member to continue.'), 'error');
                    return;
                }
            }

            const eligible = (this.selectedService && this.selectedService._eligibleStaffIds) || [];
            const label = this._nextGuestLabel || 'Me';
            const groupAppointment = this._isGroupAppointmentFlow();
            this.pendingServices.push({
                service:          { ...this.selectedService },
                options:          [...this.selectedOptions],
                staff:            { ...this.selectedStaff },
                eligibleStaffIds: eligible,
                guestLabel:       label,
                groupAppointment: groupAppointment,
                designAttachmentId: this.designUploadAttachmentId || 0,
                designUploadToken: this.designUploadToken || '',
                designImageUrl: this.designUploadImageUrl || '',
                designFileName: this.designUploadFileName || ''
            });

            this.designUploadAttachmentId = 0;
            this.designUploadToken = '';
            this.designUploadImageUrl = '';
            this.designUploadFileName = '';
            const designInput = document.getElementById('sbs-design-reference');
            if (designInput) designInput.value = '';
            $('#sbs-design-preview').empty().hide();

            this._nextGuestLabel = null;
            if (this.selectedService && !this._staffCache[this._staffCacheKey(this.selectedService.id)]) {
                this._staffCache[this._staffCacheKey(this.selectedService.id)] = [];
            }

            this.selectedService  = null;
            this.selectedCategory = null;
            this.selectedOptions  = [];
            this.selectedStaff    = null;
            this.selectedDateTime = null;
            $('#sbs-selected-service-id, #sbs-selected-staff-id, #sbs-selected-start-at, #sbs-selected-options').val('');

            this._saveSession();
            if (this._isGroupAppointmentFlow()) {
                this._showGuestReviewScreen();
            } else {
                this._showPendingServicesSummary();
                this.goToStep(4, true);
            }
        },

        // -- Fresha-style "Add guests and services" review screen -----------------
        // Shown after every service selection. Lets users see who has what service,
        // add more services per person, add guests, or continue to date/time.
        _showGuestReviewScreen() {
            const self = this;
            if (!this.pendingServices || !this.pendingServices.length) {
                this.goToStep(4, true);
                return;
            }

            const maxGuests = this._maxGuestsTogether();

            // Group services by person
            const personGroups = {};
            const personOrder  = [];
            this.pendingServices.forEach(function(s) {
                const lbl = s.guestLabel || 'Me';
                if (!personGroups[lbl]) { personGroups[lbl] = []; personOrder.push(lbl); }
                personGroups[lbl].push(s);
            });

            const totalPrice    = this.pendingServices.reduce((sum, s) => {
                return sum + this._optionsPrice(s.service, s.options);
            }, 0);
            const totalDuration = this._formatDurationRange(this._appointmentDurationRange(this.pendingServices));
            const totalServices = this.pendingServices.length;

            // Avatar colors for people
            const avatarColors = [
                { bg: 'var(--y4-primary)', text: '#fff' },
                { bg: 'var(--y4-primary-soft)', text: 'var(--y4-primary-strong)' },
                { bg: '#f2f4f7', text: '#344054' },
            ];

            // Build person rows
            const personRows = personOrder.map(function(lbl, personIdx) {
                const services  = personGroups[lbl];
                const isMe      = lbl === 'Me';
                const displayLbl = self._displayGuestLabel(lbl);
                const safeDisplayLbl = self._esc(displayLbl);
                const safeDataLbl = self._esc(lbl);
                const initial   = isMe ? (yatoonData.clientInitial || 'Y') : displayLbl.charAt(0).toUpperCase();
                const safeInitial = self._esc(initial);
                const addServiceFor = lbl === 'Me' ? __('Me') : displayLbl;
                const color     = avatarColors[personIdx % avatarColors.length];
                const guestIdx  = isMe ? 0 : (personOrder.indexOf(lbl));

                const svcLines = services.map(function(s, svcIdx) {
                    const svcName = self._svcDisplayLabelHtml(s.service, s.options);
                    const staffName = s.staff ? s.staff.name : '';
                    const dur = self._formatDurationRange(self._serviceDurationRange(s));
                    const idx = self.pendingServices.indexOf(s);
                    return `<div class="sbs-gr-svc-row" style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding:6px 0;${svcIdx < services.length - 1 ? 'border-bottom:1px solid #f3f4f6;' : ''}">
                        <div style="flex:1;min-width:0;">
                            <div style="font-size:14px;font-weight:500;color:#1a1a1a;line-height:1.3;">${svcName}</div>
                            <div style="font-size:12px;color:#9ca3af;margin-top:2px;">${dur} ${__('min')}${staffName ? ' &bull; ' + self.getFirstName(staffName) : ''}${s.designAttachmentId ? ' &bull; Reference photo uploaded' : ''}</div>
                        </div>
                        <button type="button" class="sbs-gr-remove-svc" data-idx="${idx}"
                            style="background:none;border:none;color:#d1d5db;font-size:18px;cursor:pointer;padding:4px;line-height:1;flex-shrink:0;"
                            aria-label="${__('Remove service')}" title="${__('Remove service')}">&times;</button>
                    </div>`;
                }).join('');

                return `<div class="sbs-gr-person-row" style="background:#fff;border:1px solid #f3f4f6;border-radius:14px;padding:14px 16px;display:flex;align-items:flex-start;gap:14px;">
                    <div style="flex-shrink:0;width:42px;height:42px;border-radius:50%;background:${color.bg};display:flex;align-items:center;justify-content:center;font-weight:700;font-size:16px;color:${color.text};">
                        ${safeInitial}
                    </div>
                    <div style="flex:1;min-width:0;">
                        <div style="font-weight:700;font-size:15px;color:#1a1a1a;margin-bottom:8px;">${lbl === 'Me' ? self._esc(yatoonData.clientName || 'Me') : safeDisplayLbl}</div>
                        <div class="sbs-gr-svc-list">${svcLines}</div>
                        <button type="button" class="sbs-gr-add-svc sbs-add-service-to-appt" data-person-label="${safeDataLbl}"
                            style="margin-top:10px;background:#fafafa;border:1.5px dashed #a7b0bf;border-radius:8px;padding:7px 14px;font-size:13px;color:#374151;font-weight:700;cursor:pointer;width:100%;text-align:left;">
                            ${self._esc(__('Add service for %s').replace('%s', addServiceFor))}
                        </button>
                    </div>
                    ${personOrder.length > 1 ? `<button type="button" class="sbs-gr-remove-person" data-person="${safeDataLbl}"
                        style="background:none;border:none;color:#9ca3af;font-size:20px;cursor:pointer;padding:0 0 0 4px;line-height:1;flex-shrink:0;" title="Remove ${safeDisplayLbl}">&times;</button>` : ''}
                </div>`;
            }).join('');

            // Can we add more guests?
            const guestCount = personOrder.filter(l => l !== 'Me').length;
            const canAddGuest = maxGuests > 0 && guestCount < maxGuests;
            const nextGuestLabel = this._displayGuestLabel(this._getNextGuestLabel(personOrder));
            const addGuestBtn = canAddGuest ? `
                <button type="button" id="sbs-gr-add-guest"
                    style="display:flex;align-items:center;gap:10px;background:#fff;border:1.5px dashed #d1d5db;border-radius:14px;padding:14px 16px;cursor:pointer;width:100%;text-align:left;">
                    <div style="width:42px;height:42px;border-radius:50%;border:2px dashed #d1d5db;display:flex;align-items:center;justify-content:center;font-size:20px;color:#9ca3af;flex-shrink:0;">+</div>
                    <span style="font-size:14px;font-weight:600;color:#374151;">Add ${nextGuestLabel}</span>
                </button>` : '';

            const overlay = $(`<div id="sbs-gr-overlay" class="sbs-booking-overlay" style="
                position:fixed;inset:0;background:#f9fafb;z-index:9990;
                display:flex;flex-direction:column;overflow:hidden;">
                <!-- Header -->
                <div style="background:#fff;border-bottom:1px solid #f3f4f6;padding:16px 20px;display:flex;align-items:center;gap:12px;flex-shrink:0;">
                    <button type="button" id="sbs-gr-back" style="background:none;border:none;font-size:20px;cursor:pointer;color:#111;padding:0 4px;line-height:1;">&#8592;</button>
                    <div style="flex:1;">
                        <h2 style="margin:0;font-size:20px;font-weight:700;color:#1a1a1a;line-height:1.2;">${__('Add guests and services')}</h2>
                        <p style="margin:4px 0 0;font-size:13px;color:#9ca3af;">${$('<span>').text(($('#sbs-appt-group-sub').text() || '').trim() || ('Add ' + (maxGuests === 1 ? '1 guest' : 'up to ' + (maxGuests > 0 ? maxGuests : 4) + ' guests') + '; everyone starts together')).html()}</p>
                    </div>
                    <button type="button" id="sbs-gr-close" style="background:none;border:none;font-size:22px;cursor:pointer;color:#9ca3af;padding:0 4px;line-height:1;">&times;</button>
                </div>

                <!-- Person list - scrollable -->
                <div style="flex:1;overflow-y:auto;padding:16px 20px;display:flex;flex-direction:column;gap:12px;">
                    <div id="sbs-gr-person-list" style="display:flex;flex-direction:column;gap:12px;">
                        ${personRows}
                    </div>
                    <div id="sbs-gr-add-guest-wrap">
                        ${addGuestBtn}
                    </div>
                </div>

                <!-- Footer bar -->
                <div style="background:#fff;border-top:1px solid #f3f4f6;padding:14px 20px;display:flex;align-items:center;justify-content:space-between;flex-shrink:0;">
                    <div>
                        <div style="font-size:18px;font-weight:700;color:#1a1a1a;">${ysMoneyFrom(totalPrice, self._anyPriceVaries())}</div>
                        <div style="font-size:12px;color:#9ca3af;">${totalServices} service${totalServices !== 1 ? 's' : ''} &bull; ${totalDuration} ${__('min')}</div>
                    </div>
                    <button type="button" id="sbs-gr-continue"
                        style="background:var(--yatoon-skin-primary-btn-bg,var(--y4-primary));color:#fff;border:none;border-radius:50px;padding:14px 32px;font-size:15px;font-weight:700;cursor:pointer;white-space:nowrap;">
                        Continue
                    </button>
                </div>
            </div>`);

            $('body').append(overlay);

            // Back
            overlay.on('click', '#sbs-gr-back', function() {
                overlay.remove();
                self.goToStep(3, true);
            });
            // Close (X) -> go to step 4, keep what we have
            overlay.on('click', '#sbs-gr-close', function() {
                overlay.remove();
                self._showPendingServicesSummary();
                self.goToStep(4, true);
            });

            // Continue
            overlay.on('click', '#sbs-gr-continue', function() {
                overlay.remove();
                self._showPendingServicesSummary();
                self.goToStep(4, true);
            });

            // Add guest
            overlay.on('click', '#sbs-gr-add-guest', function() {
                overlay.remove();
                self._addGuestTogether();
            });

            // Add service for person (delegated from document since it re-enters step 1)
            $(document).off('click.grAddSvc').on('click.grAddSvc', '.sbs-gr-add-svc', function() {
                const lbl = $(this).data('person-label') || null;
                overlay.remove();
                self._enterServiceSelection(lbl, true);
            });

            // Remove individual service row
            overlay.on('click', '.sbs-gr-remove-svc', function() {
                const idx = parseInt($(this).data('idx'));
                if (!isNaN(idx)) {
                    self._removePendingService(idx, function() {
                        overlay.remove();
                        if (self.pendingServices.length === 0) self.goToStep(1, true);
                        else self._showGuestReviewScreen();
                    });
                }
            });

            // Remove entire person
            overlay.on('click', '.sbs-gr-remove-person', function() {
                const lbl = $(this).data('person') || '';
                if (!lbl) return;
                // Remove all services for this person
                self.pendingServices = self.pendingServices.filter(s => (s.guestLabel || 'Me') !== lbl);
                self._saveSession();
                if (self.pendingServices.length === 0) {
                    overlay.remove();
                    self.goToStep(1, true);
                } else {
                    overlay.remove();
                    self._showGuestReviewScreen();
                }
            });
        },

        /**
         * Announce the active step to assistive technology.
         *
         * The wizard swaps its visible panel without a page navigation, so a
         * screen reader has nothing to read on transition. Writing the step
         * name into the polite live region gives the same "where am I now"
         * signal a sighted user gets from the progress bar. aria-hidden is
         * kept in sync at the same time so inactive panels are not read as
         * part of the page.
         */
        _announceStep(step) {
            try {
                const names = {
                    1: __('Choose service'),
                    2: __('Choose options'),
                    3: this._staffSelectHeading('Choose'),
                    4: __('Choose date and time'),
                    5: __('Review and confirm'),
                };
                $('.sbs-form-step').attr('aria-hidden', 'true');
                $('.sbs-step-' + step).attr('aria-hidden', 'false');
                const region = document.getElementById('sbs-a11y-status');
                if (region && names[step]) {
                    window.clearTimeout(this._a11yStatusTimer);
                    region.textContent = '';
                    window.requestAnimationFrame(() => { region.textContent = names[step]; });
                    this._a11yStatusTimer = window.setTimeout(() => { region.textContent = ''; }, 1500);
                }
                const alertRegion = document.getElementById('sbs-a11y-alert');
                if (alertRegion) alertRegion.textContent = '';
            } catch (e) { /* announcement must never break navigation */ }
        },

        /** Move keyboard focus into the panel that just became visible. */
        _focusStepHeading(step) {
            const $panel = $('.sbs-step-' + step + '.sbs-form-step');
            if (!$panel.length) return;
            const $heading = $panel.find('h1:visible, h2:visible, h3.sbs-step-section-title:visible').first();
            const $target = $heading.length ? $heading : $panel.find('[id^="sbs-step-"][id$="-label"]').first();
            if (!$target.length) return;
            $target.attr('tabindex', '-1');
            window.requestAnimationFrame(function() {
                try { $target.get(0).focus({ preventScroll: true }); } catch (e) { $target.trigger('focus'); }
            });
        },

        /**
         * Announce an error assertively.
         *
         * Validation failures are rendered as an injected .sbs-error div,
         * which a screen reader will not notice. Mirroring the text into the
         * assertive region interrupts and reads it, which is the correct
         * urgency for "your booking did not go through".
         */
        _announceError(message) {
            try {
                const region = document.getElementById('sbs-a11y-alert');
                if (region && message) {
                    region.textContent = '';
                    region.textContent = String(message);
                }
            } catch (e) { /* never break the error path itself */ }
        },

        /** Announce asynchronous time-slot state changes without reading the
         * entire slot grid back to a screen reader. */
        _announceTimesStatus(message) {
            try {
                const region = document.getElementById('sbs-times-status');
                if (!region) return;
                region.textContent = '';
                if (message) {
                    window.requestAnimationFrame(function() {
                        region.textContent = String(message);
                    });
                }
            } catch (e) { /* announcements must never break availability */ }
        },

        goToStep(step, scrollToTop = false) {
            if (this._step4RefreshTimer) {
                clearTimeout(this._step4RefreshTimer);
                this._step4RefreshTimer = null;
            }
            // The landing/service screen has its own small stylesheet. Fetch the
            // rest of the booking UI only when it is actually needed, and apply
            // the most recent requested step once that stylesheet is ready.
            if (step > 1 && !this._bookingFlowStyleReady) {
                this._pendingFlowNavigation = { step, scrollToTop };
                if (!this._bookingFlowStyleLoading) {
                    this._bookingFlowStyleLoading = true;
                    const styleReady = this._loadFeatureStyle('bookingFlow').catch(() => {
                        // A blocked stylesheet must not permanently trap the
                        // customer on step 1; continue with core fallbacks.
                    });
                    const availabilityReady = typeof this.loadAvailabilityDensity === 'function'
                        ? Promise.resolve()
                        : this._loadFeatureChunk('availability');
                    const stepsReady = window.YatoonLazyMethods && window.YatoonLazyMethods.pending('steps')
                        ? this._loadFeatureChunk('steps')
                        : Promise.resolve();
                    Promise.all([styleReady, availabilityReady, stepsReady]).then(() => {
                        if (!this._availabilityInitialized && typeof this.initWeekView === 'function') {
                            this.initWeekView();
                            this._availabilityInitialized = true;
                        }
                        this._bookingFlowStyleReady = true;
                        this._bookingFlowStyleLoading = false;
                        const pending = this._pendingFlowNavigation;
                        this._pendingFlowNavigation = null;
                        if (pending) this.goToStep(pending.step, pending.scrollToTop);
                    }).catch((error) => {
                        this._bookingFlowStyleLoading = false;
                        this._pendingFlowNavigation = null;
                        this._showToast(error && error.message ? error.message : __('The booking calendar could not be loaded.'), 'error');
                    });
                }
                return false;
            }
            if (this.currentStep === 2 && step > 2 && this.selectedService && !this._validateOptionGroups()) return false;
            // 4.6.2: single choke point for the auto-advance back-guard. Every
            // backwards move in this widget - Back button, browser Back, the
            // progress bar, the summary Edit links, the mobile accordion - ends
            // up here, so blocking on "new step is lower than the current one"
            // covers all of them at once and cannot be forgotten by a future
            // navigation path. Without this, returning to step 3 with a staff
            // member still selected could bounce the customer straight back to
            // step 4 and make Back unusable.
            // Commit a complete working appointment only at the explicit review transition.
            if (step === 5 && !this.bookingCart.length && this.selectedDateTime &&
                (this.selectedService || this.pendingServices.length) && !this._pendingAdd) {
                if (this.selectedService && !this._validateOptionGroups()) return false;
                this.addToCart();
            }
            const previousStep = this.currentStep;
            if (step < previousStep) {
                this._blockAutoAdvance();
            } else if (this._autoAdvanceTimer) {
                // Leaving the step an advance was queued for: drop it.
                clearTimeout(this._autoAdvanceTimer);
                this._autoAdvanceTimer = null;
            }
            this.currentStep = step;
            // Account access is a convenience, not a booking requirement.
            // Keep the large banner on the landing/service step only; Step 5
            // has its own compact optional sign-in control beside guest fields.
            $('.sbs-portal-banner')
                .prop('hidden', step !== 1)
                .attr('aria-hidden', step === 1 ? 'false' : 'true');
            this._announceStep(step);
            this._saveSession(); // always persist current step
            this._syncDesignUploadCard();

            // Push a history entry so browser Back stays inside the booking widget
            if (step > 1) {
                history.pushState({ sbsStep: step }, '', window.location.href);
            } else {
                // On step 1, replace so there's always one baseline entry
                history.replaceState({ sbsStep: 1 }, '', window.location.href);
            }
            
            $('#sbs-main-title').show();
            this._updateMobileFlowHeader();
            this._updateStepAccordion();
            $('.sbs-booking-summary').toggleClass('sbs-checkout-card', step === 5);
            if (step === 5) {
                $('#sbs-customer-notes').closest('details.sbs-optional-field').prop('open', window.matchMedia('(min-width: 761px)').matches || !!$('#sbs-customer-notes').val());
            }
            if (step !== 5) {
                $('#sbs-checkout-card-heading').remove();
            }
            
            if (step === 1) {
                $('#sbs-progress-bar').addClass('sbs-progress-bar-reserved').hide();
                // Show appointment-type selector only when no services are pending
                // (i.e. fresh start). Hide it once the user is actively adding services.
                const hasPendingOnStep1 = this.pendingServices && this.pendingServices.length > 0;
                const isAddingForPersonOnStep1 = !!this._nextGuestLabel;
                if (hasPendingOnStep1 || isAddingForPersonOnStep1) {
                    $('#sbs-appt-type-wrap').hide();
                } else {
                    // Only show if max-guests > 0 (the outer ready() block already hid it if 0)
                    const maxG = parseInt($('#sbs-appt-type-wrap').data('max-guests') || 0, 10);
                    if (maxG > 0) $('#sbs-appt-type-wrap').show();
                }
            } else {
                $('#sbs-progress-bar').removeClass('sbs-progress-bar-reserved').show();
                $('.sbs-prog-step').each(function() {
                    const s = parseInt($(this).data('go'));
                    $(this).removeClass('active completed clickable');
                    if (s === step) $(this).addClass('active');
                    if (s < step)  $(this).addClass('completed clickable');
                    // 4.6.1: the step indicator communicated position through
                    // CSS classes only, so a screen-reader user had no way to
                    // tell which of the five steps they were on.
                    if (s === step) {
                        $(this).attr('aria-current', 'step');
                    } else {
                        $(this).removeAttr('aria-current');
                    }
                    // Never set disabled - we handle navigation in the click handler
                    $(this).prop('disabled', false);
                });
                $('.sbs-prog-line').each(function(i) {
                    $(this).toggleClass('done', i < step - 1);
                });
            }
            
            if (step === 2) {
                $('#sbs-sidebar-next-btn').show();
                $('#sbs-cart-next-btn').show();
                // Safety net: if anything left the option cards and
                // self.selectedOptions out of step, recover before the Continue
                // button's state is computed from that array below.
                this._syncOptionSelectionFromDom();
                this._updateOptionActionSummary();
            } else {
                $('#sbs-sidebar-next-btn').hide();
                $('#sbs-cart-next-btn').hide();
            }

            // Cart bar visibility always driven by cart contents, not step number
            this._updateMobileCartBar();
            
            $('.sbs-form-step').removeClass('active');
            $(`.sbs-step-${step}`).addClass('active');
            if (previousStep !== step) this._focusStepHeading(step);

            // Update step bubbles: completed = green check, active = primary color, future = grey
            $('.sbs-booking-steps .sbs-step').each(function() {
                const s = parseInt($(this).data('step'));
                $(this).removeClass('active completed');
                if (s === step) $(this).addClass('active');
                if (s < step)  $(this).addClass('completed');
            });
            // Animate progress bar between bubbles (0% at step1, 100% at step5)
            const totalSteps = 5;
            const pct = step <= 1 ? 0 : Math.round(((step - 1) / (totalSteps - 1)) * 100);
            $('#sbs-step-progress').css('width', pct + '%');
            
            // Only scroll when explicitly requested (e.g. progress bar click), NOT on service/option clicks
            if (step > 1 && scrollToTop) {
                if (step === 3) this._scrollToStaffChoices();
                else this._scrollToFormTop();
            }
            
            if (step === 4) {
                this.updateSummary();
                const self = this;
                // 4.6.2: batch-fetch the density for the visible calendar range
                // as soon as the customer arrives on the date step. force=true
                // because the staff/service basket may have changed since the
                // last visit to this step even when the dates on screen did not.
                this.loadAvailabilityDensity(true);
                // -- FIX: Always clear stale time slots when entering step 4 --
                // This prevents clients from booking a time that was loaded for
                // a different staff/service combination.
                $('.sbs-time-slots').html(
                    self._loadingHtml(__('Loading available times...'), 'times')
                );
                this._step4RefreshTimer = setTimeout(function() {
                    self._step4RefreshTimer = null;
                    if (self.currentStep !== 4) return;
                    // Re-select the currently highlighted date (or default to today/first available)
                    let $selectedBtn = $('.sbs-day-button.selected:not(.disabled)');
                    if (!$selectedBtn.length) $selectedBtn = $('.sbs-day-button.today:not(.disabled)');
                    if (!$selectedBtn.length) $selectedBtn = $('.sbs-day-button:not(.disabled)').first();
                    if ($selectedBtn.length) {
                        $('.sbs-day-button').removeClass('selected').attr('aria-pressed', 'false');
                        $selectedBtn.addClass('selected').attr('aria-pressed', 'true');
                        const date = $selectedBtn.data('date');
                        if (date) self.loadAvailableTimes(date, true);
                    }
                }, 150);

                window._sbsGroupIntent = false;
            }
            
            if (step === 1 || (step >= 3 && step !== 4)) {
                // Restore static sidebar rows (hidden on step 5), hide step-5-only total
                $('#sbs-summary-row-service, #sbs-summary-row-staff, #sbs-summary-row-datetime, #sbs-summary-row-duration, #sbs-summary-row-total').show();
                $('#sbs-step5-total').hide();
                this.updateSummary();
            }
            if (step === 5) {
                // Payment provider UI is not part of the service-picker
                // payload. Warm it while the customer reviews the final step;
                // submission still has a guarded loader for slow connections.
                if (this._paymentsConfigured() && typeof this._ensurePaymentSdk !== 'function') {
                    this._loadFeatureChunk('payments').catch(function() {});
                }
                this.renderCart();
                this.updateSummary();
                this.updateSummaryForCheckout();
                this._renderGuestContactFields();
                this._updateLegalBoxes();
                // -- Always reset the submit button when entering step 5 ------
                // Prevents the button staying disabled after Back ->re-enter
                $('.sbs-btn-submit').prop('disabled', false);
                this._applyConfirmBtn();
            }
        },

        _selectedCheckoutServices() {
            return (this.bookingCart || []).flatMap(function(item) {
                if (item.services && item.services.length) {
                    return item.services.map(function(s) { return s.service || {}; });
                }
                return [item.service || {}];
            });
        },

        _needsPolicyBox() {
            const serviceNeedsPolicy = this._selectedCheckoutServices().some(function(s) {
                return !!s.requirePolicy;
            });
            return !!(yatoonData.policyEnabled || serviceNeedsPolicy);
        },

        _needsPolicyAck() {
            const serviceNeedsPolicy = this._selectedCheckoutServices().some(function(s) {
                return !!s.requirePolicy;
            });
            return !!((yatoonData.policyEnabled && yatoonData.policyRequireAck) || serviceNeedsPolicy);
        },

        _needsConsent() {
            const serviceNeedsConsent = this._selectedCheckoutServices().some(function(s) {
                return !!s.requireConsent;
            });
            return !!(yatoonData.consentEnabled || serviceNeedsConsent);
        },

        _updateLegalBoxes() {
            const needsPolicyBox = this._needsPolicyBox();
            const needsPolicyAck = this._needsPolicyAck();
            const needsConsent = this._needsConsent();

            $('.sbs-policy-box').toggle(needsPolicyBox);
            $('#sbs-policy-acknowledged').prop('required', needsPolicyAck);
            if (!needsPolicyBox) {
                $('#sbs-policy-acknowledged').prop('checked', false);
            }

            $('.sbs-consent-box').toggle(needsConsent);
            $('#sbs-consent-accepted').prop('required', needsConsent);
            $('#sbs-consent-signature').prop('required', needsConsent);
            if (!needsConsent) {
                $('#sbs-consent-accepted').prop('checked', false);
                $('#sbs-consent-signature').val('');
            }
        },

        _getPreloadedServiceOptions(serviceId) {
            const map = (typeof yatoonData !== 'undefined' && yatoonData.serviceOptions) ? yatoonData.serviceOptions : null;
            if (!map) return null;
            const entry = map[String(serviceId)] || map[serviceId] || null;
            const location = Number(yatoonData.locationId) || 0;
            if (location > 0) return entry && entry.locations ? (entry.locations[String(location)] || null) : null;
            return entry;
        },

        _renderServiceOptionsPayload(payload) {
            const self = this;
            const container = $('.sbs-options-container');
            self._parkDesignUploadCard();
            if (!payload || !Array.isArray(payload.options)) {
                return false;
            }
            if (
                self.selectedService
                && Object.prototype.hasOwnProperty.call(payload, 'service_allow_design_upload')
            ) {
                // The server is authoritative. This also repairs restored browser
                // sessions created before the upload flag was stored client-side.
                self.selectedService.allowDesignUpload = parseInt(payload.service_allow_design_upload, 10) === 1;
                self._saveSession();
            }
            self._optionRulesServiceId = (self.selectedService || {}).id;
            self._optionGroupRules = [];
            if (payload.options.length === 0 && !Object.values(payload.group_settings || {}).some(g => g.required)) {
                self._optionHasMainGroup = false;
                self.selectedOptions = [];
                if (self.selectedService && self.selectedService.allowDesignUpload && $('.yatoon-design-upload-card').length) {
                    container.html('<div class="sbs-option-empty-note">No additional options are required. You may add a reference photo below.</div>');
                    container.attr('data-service-id', String(self.selectedService.id));
                    self._ensureOptionActionSummary();
                    self._syncDesignUploadCard();
                    self._scrollToFormTop();
                    return true;
                }
                return false;
            }
                        // Selection groups never change the pricing role in group_name.
                        const groups = Object.create(null);
                        Object.entries(payload.group_settings || {}).forEach(([id, rule]) => { if (rule.required) groups[id] = []; });
                        payload.options.forEach(function(option) {
                            const addon = option.group_name === 'Add-on';
                            const g = addon ? (option.option_group_id || 'addons') : 'main';
                            if (!groups[g]) groups[g] = [];
                            groups[g].push(option);
                        });
                        self._optionHasMainGroup = !!(groups.main && groups.main.length);
                        const orderedGroupKeys = ['main', ...Object.keys(payload.group_settings || {}), ...Object.keys(groups), 'addons'].filter((key, index, keys) => groups[key] && keys.indexOf(key) === index && key !== 'addons');
                        if (groups.addons) orderedGroupKeys.push('addons');
                        const mainOptionsForPrice = groups.main || [];

                        const serviceName = self._esc((self.selectedService && self.selectedService.name) || __('Service'));
                        const serviceDesc = self._esc((self.selectedService && self.selectedService.description) || '');
                        const serviceImg  = self._esc((self.selectedService && self.selectedService.image_url) || '');
                        const labels = (typeof yatoonData !== 'undefined' && yatoonData.bookingLabels) ? yatoonData.bookingLabels : {};
                        const labelText = function(key, fallback) {
                            return self._esc(labels[key] || fallback);
                        };
                        const basePrice   = parseFloat((self.selectedService && self.selectedService.price) || payload.base_price || 0);
                        const baseDur     = parseInt((self.selectedService && self.selectedService.duration) || 0);
                        let priceText = basePrice > 0 ? ysFormatMoney(basePrice) : __('Price varies');
                        let durationText = baseDur ? `${baseDur} ${__('min')}+` : '';
                        if (mainOptionsForPrice.length > 0) {
                            const mainPrices = mainOptionsForPrice
                                .map(function(option) { return parseFloat(option.absolute_price); })
                                .filter(function(price) { return !isNaN(price) && price > 0; });
                            const mainDurations = mainOptionsForPrice
                                .map(function(option) { return parseInt(option.duration_minutes); })
                                .filter(function(duration) { return !isNaN(duration) && duration > 0; });
                            if (mainPrices.length > 0) {
                                const minPrice = Math.min.apply(null, mainPrices);
                                const maxPrice = Math.max.apply(null, mainPrices);
                                priceText = minPrice === maxPrice ? ysFormatMoney(minPrice) : __('from') + ' ' + ysFormatMoney(minPrice);
                            }
                            if (mainDurations.length > 0) {
                                const minDuration = Math.min.apply(null, mainDurations);
                                const maxDuration = Math.max.apply(null, mainDurations);
                                durationText = minDuration === maxDuration ? `${minDuration} ${__('min')}` : `${minDuration}-${maxDuration} ${__('min')}`;
                            }
                        }
                        let html = `
                            <div class="sbs-service-detail-panel">
                                ${serviceImg ? `<div class="sbs-service-detail-image"><img src="${serviceImg}" alt="${serviceName}" loading="lazy" style="display:block;width:100%;height:auto;"></div>` : ''}
                                <div class="sbs-service-detail-copy">
                                    <h3 class="sbs-service-detail-title">${serviceName}</h3>
                                    <div class="sbs-service-detail-meta">
                                        <span>${durationText}</span>
                                        <span>${priceText}</span>
                                    </div>
                                    ${serviceDesc ? `<details class="sbs-service-detail-description"><summary>${self._esc(__('About this service'))}</summary><p class="sbs-service-detail-desc">${serviceDesc}</p></details>` : ''}
                                </div>
                            </div>
                            <div class="sbs-related-options-head ${(!labels.relatedTitle || labels.relatedTitle === 'Choose what fits your visit') && (!labels.relatedHint || labels.relatedHint === 'Tap to select') && (!labels.relatedEyebrow || labels.relatedEyebrow === 'Related choices') ? 'is-default-copy' : ''}">
                                <div>
                                    <div class="sbs-related-eyebrow">${labelText('relatedEyebrow', __('Related choices'))}</div>
                                    <h4>${labelText('relatedTitle', __('Choose what fits your visit'))}</h4>
                                </div>
                                <span>${labelText('relatedHint', __('Tap to select'))}</span>
                            </div>
                        `;

                        orderedGroupKeys.forEach(function(groupKey) {
                            const isAddon = groupKey !== 'main';
                            const first = groups[groupKey][0] || {};
                            const config = (payload.group_settings || {})[groupKey];
                            const required = !isAddon || !!(config ? config.required : first.group_required);
                            const mode = !isAddon ? 'single' : (config ? config.mode : (first.selection_mode || 'multiple'));
                            const groupLabel = config ? self._esc(config.name) : (isAddon ? labelText('addonGroupLabel', __('Recommended add-ons')) : labelText('mainGroupLabel', __('Choose one option')));
                            const groupHelp = (required ? __('Required') : __('Optional')) + ' · ' + (mode === 'single' ? __('Choose one') : __('Choose multiple')) + (isAddon ? ' · ' + (labels.addonBadge || __('Add-on')) : '');
                            const display = isAddon && config ? (config.display || 'fixed') : 'fixed';
                            const collapsible = display !== 'fixed';
                            const remembered = ((self._optionExpansion || {})[String(self.selectedService.id)] || {})[groupKey];
                            const expanded = !collapsible || (typeof remembered === 'boolean' ? remembered : display !== 'collapsed');
                            const bodyId = 'sbs-group-body-' + self._esc(groupKey);
                            const groupHeading = collapsible ? `<button type="button" class="sbs-option-group-toggle" aria-expanded="${expanded}" aria-controls="${bodyId}"><span class="sbs-option-group-copy"><span class="sbs-option-group-title">${groupLabel}</span><span class="sbs-option-group-rule">${self._esc(groupHelp)}</span><span class="sbs-option-group-selected" aria-live="polite"></span></span><span class="sbs-option-group-chevron" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none"><path d="m6 9 6 6 6-6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span></button>` : groupLabel;
                            const clearButton = !required ? `<button type="button" class="sbs-clear-option-group" aria-label="${self._esc(__('Clear selection') + ': ' + (config ? config.name : __('Add-ons')))}" hidden disabled>${__('Clear selection')}</button>` : '';
                            self._optionGroupRules.push({ id: groupKey, label: config ? config.name : (isAddon ? __('Add-ons') : __('Main service')), mode, required, min: Number(config ? config.min || (required ? 1 : 0) : first.group_min || 0), max: Number(config ? config.max || 0 : first.group_max || 0), ids: groups[groupKey].map(o => Number(o.id)) });
                            let addonRank = 0;

                            html += `
                                <section class="sbs-option-section ${isAddon ? 'sbs-option-section-addon' : 'sbs-option-section-main'} ${required ? 'is-required' : 'is-optional'} ${collapsible ? 'sbs-option-section-collapsible' : ''} ${expanded ? '' : 'is-collapsed'}" data-option-kind="${isAddon ? 'addon' : 'main'}" data-option-required="${required ? '1' : '0'}" data-option-mode="${mode}">
                                    <div class="sbs-option-section-head">
                                        <h4 id="sbs-group-title-${self._esc(groupKey)}">${groupHeading}</h4>
                                        ${collapsible ? clearButton : `<p><span class="sbs-option-group-rule">${self._esc(groupHelp)}</span>${clearButton}</p>`}
                                    </div>
                                    <div class="sbs-option-group-body" id="${bodyId}" ${expanded ? '' : 'hidden'}>
                                    <div class="sbs-option-group" role="${mode === 'single' ? 'radiogroup' : 'group'}" aria-labelledby="sbs-group-title-${self._esc(groupKey)}" ${mode === 'single' ? `aria-required="${required}"` : ''} data-option-group-id="${self._esc(groupKey)}" data-group="${self._esc(groupKey)}" data-multi="${mode === 'multiple' ? '1' : '0'}" data-required="${required ? '1' : '0'}">
                            `;

                            groups[groupKey].forEach(function(option) {
                                if (isAddon) addonRank++;
                                const absolutePrice = parseFloat(option.absolute_price);
                                const priceVaries = ysPriceVaries({ name: option.name, price: absolutePrice, price_mode: option.price_mode });
                                const priceDisplay = priceVaries ? __('Price varies') : (absolutePrice === 0 ? __('Included') : (isAddon ? '+' : '') + ysFormatMoney(absolutePrice));

                                let displayName = option.name;
                                if (option.name.toLowerCase() === 'regular' || option.name === self.selectedService.name) {
                                    displayName = self.selectedService.name;
                                }
                                // The badge below carries this information more clearly than
                                // a muted parenthetical appended to the option name.
                                if (priceVaries) {
                                    displayName = String(displayName).replace(/\s*\(price\s+varies[^)]*\)\s*$/i, '').trim() || displayName;
                                }
                                const safeName = self._esc(displayName);
                                const safeDesc = self._esc(option.description || '');
                                const badgeChoice = String(option.badge_label || '').toLowerCase();
                                let badge = '';
                                let badgeKind = '';
                                if (isAddon) {
                                    if (badgeChoice === 'recommended') {
                                        badge = labelText('recommendedBadge', __('Recommended'));
                                        badgeKind = 'recommended';
                                    } else if (badgeChoice === 'popular') {
                                        badge = labelText('popularBadge', __('Popular'));
                                        badgeKind = 'popular';
                                    } else if (badgeChoice === 'addon') {
                                        badge = labelText('addonBadge', __('Add-on'));
                                        badgeKind = 'addon';
                                    } else if (badgeChoice !== 'none') {
                                        badgeKind = addonRank === 1 ? 'recommended' : (addonRank === 2 ? 'popular' : 'addon');
                                        badge = badgeKind === 'recommended' ? labelText('recommendedBadge', __('Recommended')) : (badgeKind === 'popular' ? labelText('popularBadge', __('Popular')) : labelText('addonBadge', __('Add-on')));
                                    }
                                }

                                const inputType = mode === 'multiple' ? 'checkbox' : 'radio';
                                html += `
                                    <div class="sbs-option-item ${isAddon ? 'sbs-option-addon' : 'sbs-option-main'}"
                                         data-price="${option.price_modifier}"
                                         data-absolute-price="${absolutePrice}"
                                         data-duration="${option.duration_minutes}"
                                         data-group="${isAddon ? 'Add-on' : ''}"
                                         data-option-group-id="${self._esc(groupKey)}"
                                         data-price-mode="${self._esc(option.price_mode || 'auto')}"
                                         data-option-name="${self._esc(option.name)}"
                                         data-linked-service-id="${option.linked_service_id || ''}"
                                         data-allow-design-upload="${parseInt(option.allow_design_upload || 0)}"
                                         data-square-id="${self._esc(option.square_id || '')}">
                                        <input type="${inputType}" name="sbs-option-${self._esc(groupKey)}" class="sbs-option-checkbox" value="${option.id}" id="option-${option.id}">
                                        <label for="option-${option.id}" class="sbs-option-info">
                                            ${badge ? `<span class="sbs-option-badge sbs-option-badge-${badgeKind || 'addon'}">${badge}</span>` : ''}
                                            <div class="sbs-option-name">${safeName}</div>
                                            ${priceVaries ? `<span class="sbs-option-variable-badge">${__('Price varies by design')}</span>` : ''}
                                            ${safeDesc ? `<div class="sbs-option-description">${safeDesc}</div>` : ''}
                                            ${Number(option.duration_minutes) > 0 ? `<div class="sbs-option-duration">${option.duration_minutes} ${__('min')}</div>` : ''}
                                        </label>
                                        <span class="sbs-option-price ${priceVaries ? 'is-variable' : ''}">${priceDisplay}</span>
                                        <span class="sbs-option-check" aria-hidden="true">&#10003;</span>
                                    </div>
                                `;
                            });

                            html += '</div></div></section>';
                        });

                        container.html(html);
                        // Stamp which service these cards belong to, so
                        // _syncOptionSelectionFromDom() can never adopt options
                        // left on screen from a previously viewed service.
                        container.attr('data-service-id', String((self.selectedService && self.selectedService.id) || ''));
                        self._ensureOptionActionSummary();

                        // -- EDIT MODE: restore previously selected options --------------
                        // When the user clicks EDIT on a pending service, _editPendingService
                        // pre-populates self.selectedOptions with the existing choices.
                        // We must reflect that state in the UI checkboxes - otherwise the
                        // user sees an empty form, re-selects everything, and ends up with
                        // duplicates (old options + new options stacked on top).
                        if (self.selectedOptions && self.selectedOptions.length > 0) {
                            const existingIds = self.selectedOptions.map(o => o.id);
                            existingIds.forEach(function(optId) {
                                const $cb = container.find('.sbs-option-checkbox[value="' + optId + '"]');
                                if ($cb.length) {
                                    $cb.prop('checked', true);
                                    $cb.closest('.sbs-option-item').addClass('selected');
                                }
                            });
                        }
                        else {
                            payload.options.filter(option => option.default_selected).forEach(option => {
                                container.find('.sbs-option-checkbox[value="' + option.id + '"]').prop('checked', true);
                            });
                            // A required group with a single choice has nothing to decide: preselect it.
                            container.find('.sbs-option-section.is-required .sbs-option-group').each(function() {
                                const $only = $(this).find('.sbs-option-checkbox');
                                if ($only.length === 1 && !$only.is(':checked')) $only.prop('checked', true);
                            });
                        }
                        // Refresh prices, names and roles from the current catalog.
                        // Native radios normalize any old multi-selection in a new single group.
                        self.selectedOptions = [];
                        container.find('.sbs-option-item').removeClass('selected');
                        self._syncOptionSelectionFromDom();
                        $('#sbs-selected-options').val(JSON.stringify(self.selectedOptions.map(o => o.id)));
                        self._updateOptionActionSummary();
                        self._syncDesignUploadCard();

                        self._scrollToFormTop();
            return true;
        },

        _loadingHtml(message, kind) {
            const shape = kind === 'times' ? 'times' : 'cards';
            const count = shape === 'times' ? 6 : 3;
            const placeholders = Array.from({ length: count }, () => '<span class="sbs-skeleton-item"></span>').join('');
            return '<div class="sbs-loading sbs-loading-skeleton" role="status" aria-live="polite">'
                + '<span class="sbs-loading-label">' + this._esc(message) + '</span>'
                + '<div class="sbs-skeleton-grid sbs-skeleton-' + shape + '" aria-hidden="true">' + placeholders + '</div></div>';
        },

        _renderLoadError($container, kind) {
            const message = kind === 'options' ? __('Could not load service options.') : __('Could not load %s.').replace('%s', this._staffTitle('plural'));
            $container.html('<div class="sbs-load-error" role="alert"><strong>' + this._esc(message) + '</strong><p>' + this._esc(__('Check your connection and try again.')) + '</p><button type="button" class="sbs-retry-load" data-load="' + kind + '">' + this._esc(__('Try again')) + '</button></div>');
        },

        loadServiceOptions() {
            const self = this;
            const container = $('.sbs-options-container');
            if (!self.selectedService || !self.selectedService.id) return;
            const requestServiceId = self.selectedService.id;
            const requestSeq = ++self._optionsSeq;
            self._optionRulesServiceId = null;
            if (self._optionsRequest && self._optionsRequest.readyState !== 4) {
                try { self._optionsRequest.abort(); } catch(e) {}
            }
            self._parkDesignUploadCard();
            container.html(self._loadingHtml(__('Loading options...'), 'cards'));
            container.removeAttr('data-service-id');
            self.goToStep(2);

            const preloaded = self._getPreloadedServiceOptions(requestServiceId);
            if (preloaded) {
                self._optionsRequest = null;
                if (self._renderServiceOptionsPayload(preloaded)) {
                    return;
                }
                container.html('');
                self.selectedOptions = [];
                self.goToStep(3);
                self.loadAvailableStaff();
                return;
            }
            
            self._optionsRequest = $.ajax({
                url: yatoonData.ajax_url,
                type: 'POST',
                timeout: 30000,
                data: {
                    action:     'yatoon_get_service_options',
                    nonce:      yatoonData.nonce,
                    service_id: requestServiceId
                },
                success: function(response) {
                    if (requestSeq !== self._optionsSeq || !self.selectedService || String(self.selectedService.id) !== String(requestServiceId)) return;
                    if (response && response.success && response.data && Array.isArray(response.data.options) && response.data.options.length > 0) {
                        self._renderServiceOptionsPayload(response.data);
                    } else if (response && response.success && response.data && Array.isArray(response.data.options)) {
                        if (!self._renderServiceOptionsPayload(response.data)) {
                            container.html('');
                            self.selectedOptions = [];
                            self.goToStep(3);
                            self.loadAvailableStaff();
                        }
                    } else {
                        self._renderLoadError(container, 'options');
                    }
                },
                error: function(xhr, status) {
                    if (requestSeq !== self._optionsSeq || status === 'abort') return;
                    self._renderLoadError(container, 'options');
                    self._ensureOptionActionSummary();
                },
                complete: function() {
                    if (requestSeq === self._optionsSeq && self._optionsRequest && self._optionsRequest.readyState === 4) {
                        self._optionsRequest = null;
                    }
                }
            });
        },

        _bindSummaryEditButtons() {
            const self = this;
            $(document).on('click', '.sbs-summary-edit-btn', function() {
                const step = parseInt($(this).data('goto'));
                if (!step) return;
                const hasService = !!self.selectedService || self.pendingServices.length > 0;
                const canEdit = {
                    1: hasService,
                    2: hasService && self.selectedOptions.length > 0,
                    3: !!self.selectedStaff,
                    4: !!self.selectedDateTime
                };
                // Preserve the empty server-rendered summary as display-only
                // even if a theme overrides its hidden button attributes.
                if (!canEdit[step]) return;
                if (step === 3) {
                    self.goToStep(3);
                    self.loadAvailableStaff();
                } else {
                    self.goToStep(step, true);
                }
            });
        },

        // A signed-in customer's saved preference is the starting choice (4.11.0);
        // they can still change it for any booking.
        _defaultGenderPreference() {
            const saved = window.yatoonData && yatoonData.genderPreferenceEnabled ? yatoonData.customerGenderPreference : '';
            return saved === 'female' || saved === 'male' ? saved : 'any';
        },

        _genderPreferenceFor(row) {
            const value = row && row.staff && row.staff.gender_preference
                || row && row.service && row.service._genderPreference || this._defaultGenderPreference();
            return ['any', 'female', 'male'].includes(value) ? value : 'invalid';
        },

        _currentGenderPreference() {
            return this._genderPreferenceFor({ service: this.selectedService });
        },

        _genderAnyName(preference) {
            if (preference === 'female') return __('Any available female %s').replace('%s', this._staffTitle('singular'));
            if (preference === 'male') return __('Any available male %s').replace('%s', this._staffTitle('singular'));
            return __('Any available %s').replace('%s', this._staffTitle('singular'));
        },

        _genderAnyNote(preference) {
            const lead = preference === 'female'
                ? __('We’ll match you with an available female %s.').replace('%s', this._staffTitle('singular'))
                : (preference === 'male'
                    ? __('We’ll match you with an available male %s.').replace('%s', this._staffTitle('singular'))
                    : __('We’ll match you with any available %s, regardless of gender.').replace('%s', this._staffTitle('singular')));
            const note = (window.yatoonData && window.yatoonData.bookingLabels && window.yatoonData.bookingLabels.anyStaffNote)
                || __('Prefer a specific %s? Select one.').replace('%s', this._staffTitle('singular'));
            return `${lead} ${note}`;
        },

        _filterGenderStaff(rows, preference) {
            return (rows || []).filter(staff => Number(staff.id) === 0 || preference === 'any' || staff.gender === preference);
        },

        _renderGenderPreference() {
            const self = this;
            const enabled = !!yatoonData.genderPreferenceEnabled;
            const $grid = $('.sbs-staff-grid');
            let $control = $grid.prev('.sbs-gender-preference');
            // Keep a restored restriction visible even if the shop disabled new choices.
            if (!enabled && self._currentGenderPreference() === 'any') { $control.remove(); return; }
            if (!$control.length) {
                $control = $('<fieldset class="sbs-gender-preference"><legend></legend><div class="sbs-gender-preference-options"></div></fieldset>');
                $grid.before($control);
            }
            $control.find('legend').text(__('Gender preference'));
            const preference = self._currentGenderPreference();
            const labels = {any: __('No preference'), female: __('Female only'), male: __('Male only')};
            $control.find('.sbs-gender-preference-options').html(Object.keys(labels).map(value =>
                `<label class="sbs-gender-choice"><input type="radio" name="yatoon-technician-preference" value="${value}" ${value === preference ? 'checked' : ''}><span>${self._esc(labels[value])}</span></label>`
            ).join(''));
            $control.off('change.yatoonGender').on('change.yatoonGender', 'input', function() {
                if (!self.selectedService) return;
                self.selectedService._genderPreference = this.value;
                self.selectedStaff = null;
                self.selectedDateTime = null;
                self._instantStaffId = null;
                self._timesSeq = (self._timesSeq || 0) + 1;
                self._densitySeq = (self._densitySeq || 0) + 1;
                self._densityKey = '';
                self._dateAvailability = {};
                self._dateSlotCache = {};
                self._inlineLookaheadSeq = (self._inlineLookaheadSeq || 0) + 1;
                if (self._timesDebounceTimer) { clearTimeout(self._timesDebounceTimer); self._timesDebounceTimer = null; }
                if (self._timesRequest && self._timesRequest.abort) self._timesRequest.abort();
                if (self._densityRequest && self._densityRequest.abort) self._densityRequest.abort();
                $('.sbs-time-slots').empty();
                $('#sbs-selected-staff-id, #sbs-selected-start-at').val('');
                self._applyStaffPrice();
                self.loadAvailableStaff();
                self.updateSummary();
                self._saveSession();
            });
        },

        _getPreloadedServiceStaff(serviceId) {
            const map = (typeof yatoonData !== 'undefined' && yatoonData.serviceStaff) ? yatoonData.serviceStaff : null;
            if (!map) return null;
            return map[String(serviceId)] || map[serviceId] || null;
        },

        _renderStaffList(staffList) {
            const self = this;
            const container = $('.sbs-staff-grid');
            self._renderGenderPreference();
            if (!Array.isArray(staffList) || staffList.length === 0) {
                container.html('<p>' + self._esc(__('No staff available. Please try again later.')) + '</p>');
                return false;
            }

            // Cache raw employees, never a range calculated for another option selection.
            if (self.selectedService) self._staffCache[self._staffCacheKey(self.selectedService.id)] = staffList;
            const preference = self._currentGenderPreference();
            staffList = self._filterGenderStaff(staffList, preference).map(staff => Object.assign({}, staff));
            const realMatches = staffList.filter(staff => Number(staff.id) !== 0);
            if (!realMatches.length) {
                self.selectedStaff = null;
                container.html('<p role="status" class="sbs-gender-empty">' + self._esc(__('No %s match your preference for this service. Please change your preference or contact us.').replace('%s', self._staffTitle('plural'))) + '</p>');
                return false;
            }
            staffList.forEach(staff => { if (Number(staff.id) === 0) staff.name = self._genderAnyName(preference); });
            // "Any available" uses the longest duration among the actual
            // eligible employees for the currently selected variation/add-ons.
            // The value stays internal; staff cards deliberately do not expose
            // speed differences to customers.
            const namedStaff = staffList.filter(staff => parseInt(staff.id, 10) !== 0);
            const anyStaff = staffList.find(staff => parseInt(staff.id, 10) === 0);
            if (anyStaff && namedStaff.length) {
                const catalogDuration = self._serviceCatalogDuration({ service: self.selectedService, options: self.selectedOptions });
                const selectedDurations = namedStaff.map(staff => self._serviceDuration({ service: self.selectedService, options: self.selectedOptions, staff: staff }));
                const shortestSelectedDuration = Math.min.apply(null, selectedDurations);
                const longestSelectedDuration = Math.max.apply(null, selectedDurations);
                const baseDuration = parseInt(self.selectedService && self.selectedService.duration, 10) || catalogDuration;
                anyStaff.default_duration_minutes = baseDuration;
                anyStaff.duration_minutes = Math.max(1, baseDuration + longestSelectedDuration - catalogDuration);
                anyStaff.duration_min_minutes = shortestSelectedDuration;
                anyStaff.duration_max_minutes = longestSelectedDuration;
                anyStaff.option_durations = {};
            }

            const eligibleIds = staffList.filter(s => parseInt(s.id) !== 0).map(s => Number(s.id));
            if (self.selectedService) self.selectedService._eligibleStaffIds = eligibleIds;

            // -- Time-aware staff conflict detection ------------------------------
            // If other services are already queued up (this guest's earlier services in
            // the same visit, or another guest's service running in parallel at the same
            // start time), hide any named staff member who is still occupied during this
            // service's real-time window. They automatically reappear once whatever they
            // were doing ends before this service's window starts.
            const myLabel = self._nextGuestLabel || 'Me';
            const myStart = self._nextOffsetForGuest(myLabel);
            const myDur   = self._serviceDuration({ service: self.selectedService, options: self.selectedOptions });
            const myEnd   = myStart + myDur;
            const busyIds = self._computeBusyStaffIds(myStart, myEnd, null);

            const visibleStaffList = busyIds.size
                ? staffList.filter(s => parseInt(s.id) === 0 || !busyIds.has(String(s.id)))
                : staffList;
            const namedVisible = visibleStaffList.filter(s => parseInt(s.id) !== 0);

            if (self.selectedService && self.selectedService.allowStaffSelect === false && !yatoonData.genderPreferenceEnabled && preference === 'any') {
                const automatic = staffList.find(s => parseInt(s.id) === 0) || staffList[0];
                self.selectedStaff = { id: 0, name: __('Any staff'), duration_minutes: automatic.duration_minutes, default_duration_minutes: automatic.default_duration_minutes, duration_min_minutes: automatic.duration_min_minutes, duration_max_minutes: automatic.duration_max_minutes };
                self._commitSelectedStaff();
                return true;
            }

            // Every named staff member is busy during this window - don't silently fall
            // back to "Any staff" (that could double-book someone); let the customer know.
            if (busyIds.size > 0 && namedVisible.length === 0) {
                container.html('<p role="status">' + self._esc(__('No %s are available at that time. Try another time or change the service order.').replace('%s', self._staffTitle('plural'))) + '</p>');
                return false;
            }

            // 4.6.2: the "only one possible staff member, skip step 3" shortcut
            // is right on the way FORWARD and wrong on the way back. Pressing
            // Back from step 4 lands here, and 4.6.1 immediately re-committed
            // the same lone staff member and threw the customer straight back to
            // step 4 - Back was unusable at a single-stylist salon. When the
            // auto-advance guard is armed (i.e. we got here by going backwards)
            // fall through to the normal render instead: the one card is drawn
            // and pre-selected below, so the customer sees a real step 3 and can
            // keep going back. Forward navigation never arms the guard, so the
            // skip still happens where it helps.
            if (!yatoonData.genderPreferenceEnabled && preference === 'any' && visibleStaffList.length === 1 && Date.now() >= self._autoAdvanceBlockedUntil) {
                const staff = visibleStaffList[0];
                self.selectedStaff = { id: staff.id, name: staff.name, image_url: staff.image_url, price_override: staff.price_override, duration_minutes: staff.duration_minutes, default_duration_minutes: staff.default_duration_minutes, option_durations: staff.option_durations || {} };
                self._applyStaffPrice();
                self._commitSelectedStaff();
                return true;
            }

            let html = '';
            visibleStaffList.forEach(function(staff) {
                const displayName = self.getFirstName(staff.name);
                const isAny = parseInt(staff.id, 10) === 0;
                html += `
                    <div class="sbs-staff-card ${isAny ? 'sbs-staff-card-any' : ''}" role="button" tabindex="0" aria-pressed="false" aria-label="${self._esc(__('Choose %s').replace('%s', displayName))}" data-staff-id="${staff.id}" data-staff-name="${self._esc(staff.name)}" data-duration-minutes="${parseInt(staff.duration_minutes) || 0}" data-duration-min-minutes="${parseInt(staff.duration_min_minutes) || 0}" data-duration-max-minutes="${parseInt(staff.duration_max_minutes) || 0}" data-default-duration-minutes="${parseInt(staff.default_duration_minutes) || 0}" data-option-durations="${encodeURIComponent(JSON.stringify(staff.option_durations || {}))}" data-price-override="${staff.price_override === null || typeof staff.price_override === 'undefined' ? '' : Number(staff.price_override)}">
                        ${staff.image_url ? `<div class="sbs-staff-image"><img src="${self._esc(staff.image_url)}" alt="${self._esc(displayName)}" loading="lazy"></div>` : `<div class="sbs-staff-image sbs-staff-initial"${isAny && __('Any').length > 5 ? ' data-long="1"' : ''}>${isAny ? self._esc(__('Any')) : self._esc(displayName.charAt(0))}</div>`}
                        <div class="sbs-staff-name">${self._esc(displayName)}</div>
                        ${isAny ? `<div class="sbs-staff-bio">${self._esc(self._genderAnyNote(preference))}</div>` : (staff.bio ? `<div class="sbs-staff-bio">${self._esc(staff.bio)}</div>` : '') }
                    </div>
                `;
            });

            container.html(html);
            const selectedStaffId = self.selectedStaff ? String(self.selectedStaff.id) : '';
            const $selectedCard = selectedStaffId
                ? container.find('.sbs-staff-card').filter(function() {
                    return String($(this).data('staff-id')) === selectedStaffId;
                }).first()
                : $();
            const $anyCard = container.find('.sbs-staff-card-any').first();
            if ($selectedCard.length) {
                self._selectStaffCard($selectedCard);
            } else if (self._instantStaffId) {
                const $instantStaff = container.find('.sbs-staff-card').filter(function() {
                    return String($(this).data('staff-id')) === String(self._instantStaffId);
                }).first();
                if ($instantStaff.length) self._selectStaffCard($instantStaff);
                else if ($anyCard.length) self._selectStaffCard($anyCard);
            } else if ($anyCard.length) {
                self._selectStaffCard($anyCard);
            }
            self._instantStaffId = null;
            self._scrollToStaffChoices();
            return true;
        },

        loadAvailableStaff() {
            const self = this;
            const container = $('.sbs-staff-grid');
            if (!self.selectedService || !self.selectedService.id) return;
            if (self.currentStep === 2 && !self._validateOptionGroups()) return;
            const requestServiceId = self.selectedService.id;
            const requestSeq = ++self._staffSeq;
            if (self._staffRequest && self._staffRequest.readyState !== 4) {
                try { self._staffRequest.abort(); } catch(e) {}
            }
            container.html(self._loadingHtml(__('Loading staff...'), 'cards'));
            self.goToStep(3);

            const preloaded = self._getPreloadedServiceStaff(requestServiceId);
            if (preloaded && Array.isArray(preloaded.staff)) {
                self._staffRequest = null;
                self._renderStaffList(preloaded.staff);
                return;
            }
            
            self._staffRequest = $.ajax({
                url: yatoonData.ajax_url,
                type: 'POST',
                timeout: 30000,
                data: {
                    action:     'yatoon_get_available_staff',
                    nonce:      yatoonData.nonce,
                    service_id: requestServiceId,
                    option_ids: JSON.stringify(self.selectedOptions.map(option => parseInt(option.id, 10)).filter(Boolean))
                },
                success: function(response) {
                    if (requestSeq !== self._staffSeq || !self.selectedService || String(self.selectedService.id) !== String(requestServiceId)) return;
                    if (response && response.success && response.data && Array.isArray(response.data.staff)) {
                        self._renderStaffList(response.data.staff);
                    } else {
                        self._renderLoadError(container, 'staff');
                    }
                },
                error: function(xhr, status) {
                    if (requestSeq !== self._staffSeq || status === 'abort') return;
                    self._renderLoadError(container, 'staff');
                },
                complete: function() {
                    if (requestSeq === self._staffSeq && self._staffRequest && self._staffRequest.readyState === 4) {
                        self._staffRequest = null;
                    }
                }
            });
        },

        /**
         * 4.6.2: debounced entry point for the time-slot lookup.
         *
         * There was no debounce anywhere in this file. De-duplication relied on
         * the sequence number plus abort() below: a burst of five rapid date
         * taps still fired five POSTs, and aborting only drops the RESPONSE --
         * PHP had already begun a full availability scan for each one. On a
         * salon with several staff that is the most expensive endpoint in the
         * plugin, being hit as fast as a customer can tap.
         *
         * Which call sites pass immediate = true, and why:
         *
         *   - Anything the customer directly and deliberately asked for: the
         *     day-button click, the Today/Tomorrow shortcuts, the "find next
         *     opening" jump, the Back button landing on step 4, and entering
         *     step 4. These are one-shot and the customer is watching the slot
         *     list, so a 250ms stall would read as lag for no benefit. They also
         *     cannot burst - a second click supersedes the first, which the
         *     existing sequence/abort pair already handles.
         *
         *   - Everything else debounces: staff swapped in the pending-services
         *     banner, services reordered with the up/down arrows, a service
         *     removed from the cart, accordion step jumps. These fire from
         *     repeatable controls where the customer plausibly makes several
         *     adjustments in a row, and each one invalidates the previous
         *     query. Collapsing those into one request is exactly the case
         *     debouncing exists for.
         *
         * @param {string}  date      Y-m-d.
         * @param {boolean} immediate Skip the debounce window.
         */
        loadAvailableTimes(date, immediate) {
            const self = this;
            if (self._timesDebounceTimer) {
                clearTimeout(self._timesDebounceTimer);
                self._timesDebounceTimer = null;
            }
            if (immediate === true) {
                self._loadAvailableTimesNow(date);
                return;
            }
            self._timesDebounceTimer = setTimeout(function() {
                self._timesDebounceTimer = null;
                self._loadAvailableTimesNow(date);
            }, 250);
        },

        // 4.6.2: the original loadAvailableTimes() body, unchanged, moved behind
        // the debounce above. Everything that must run without delay calls
        // loadAvailableTimes(date, true) rather than reaching in here.
        _loadAvailableTimesNow(date, backgroundLookup) {
            const self = this;
            const isBackground = !!backgroundLookup;
            const backgroundSeq = isBackground && backgroundLookup.seq ? backgroundLookup.seq : 0;
            const container = $('.sbs-time-slots');
            if (!isBackground) {
                $('#sbs-next-openings').hide().empty();
                self._updateDateAvailabilityMeter(date, null);
                self._announceTimesStatus(__('Loading available times...'));
            }

            // -- FIX: Multi-service support ------------------------------------
            // When pendingServices has items (user added multiple services/staff),
            // we must query using ALL staff IDs so the backend finds slots where
            // every staff member is free at the same time.
            let activeSvc, activeStaff, activeOptions, allStaffIds, allOptionIds;
            // Square must receive every selected variation, including add-ons,
            // so Step 4 validates the exact same appointment as confirmation.
            let mainOptionIds = [], addonOptionIds = [];

            // Per-staff option IDs: [[optId,...], [optId,...]] - same index order as allStaffIds
            let allOptionIdsPerStaff = [];

            if (self.pendingServices.length > 0) {
                activeSvc     = self.pendingServices[0].service;
                activeStaff   = self.pendingServices[0].staff;
                activeOptions = self.pendingServices[0].options;
                // NOTE: Do NOT use .filter(Boolean) here - that would strip id=0 ("Any staff"),
                // which must be passed to the backend so it knows to apply Case B expansion logic.
                allStaffIds   = self.pendingServices.map(s => s.staff ? s.staff.id : 0);
                allOptionIds  = self.pendingServices.flatMap(s => s.options.map(o => o.id));
                // For multi-service, split main vs addon per service.
                // IMPORTANT: if filtering out addons leaves an empty list, fall back to ALL options -                 // some services mark their primary option (e.g. "Full Set") as is_addon by mistake,
                // and sending empty option_ids causes the backend to pick the wrong Square variation.
                addonOptionIds = self.pendingServices.flatMap(s => s.options.filter(o => o.is_addon).map(o => o.id));
                mainOptionIds  = self.pendingServices.flatMap(s => {
                    const main = s.options.filter(o => !o.is_addon).map(o => o.id);
                    return main.length > 0 ? main : s.options.map(o => o.id); // fallback: all options
                });
                allOptionIdsPerStaff = self.pendingServices.map(s => s.options.map(o => o.id));
                // If malformed catalog data marks every selected option as an
                // add-on, the fallback above promotes those IDs to primary
                // variations. They must not also be sent as add-on segments.
                const promotedMainIds = new Set(mainOptionIds.map(id => String(id)));
                addonOptionIds = addonOptionIds.filter(id => !promotedMainIds.has(String(id)));
            } else {
                activeSvc     = self.selectedService;
                activeStaff   = self.selectedStaff;
                activeOptions = self.selectedOptions;
                allStaffIds   = activeStaff ? [activeStaff.id] : [];
                allOptionIds  = activeOptions.map(o => o.id);
                // KEY FIX: Only main (non-addon) options determine which Square variation to query.
                // Add-ons are extra time/price but NOT separate Square service variations.
                // Using addon variation IDs in search_availability returns wrong duration results.
                // HOWEVER: if filtering out addons leaves nothing, fall back to all options -                 // the primary option may be incorrectly tagged as addon in some services.
                mainOptionIds  = activeOptions.filter(o => !o.is_addon).map(o => o.id);
                if (mainOptionIds.length === 0) mainOptionIds = activeOptions.map(o => o.id);
                addonOptionIds = activeOptions.filter(o => o.is_addon).map(o => o.id);
                const promotedMainIds = new Set(mainOptionIds.map(id => String(id)));
                addonOptionIds = addonOptionIds.filter(id => !promotedMainIds.has(String(id)));
                allOptionIdsPerStaff = [mainOptionIds];
            }

            if (!activeSvc) {
                container.html('<p style="color:#c00;text-align:center;padding:20px;">' + self._esc(__('Please select a service first.')) + '</p>');
                self._announceTimesStatus(__('Please select a service first.'));
                return;
            }
            const requestSeq = isBackground ? 0 : ++self._timesSeq;
            if (!isBackground && self._timesRequest && self._timesRequest.readyState !== 4) {
                try { self._timesRequest.abort(); } catch(e) {}
            }
            if (!isBackground) {
                container.html(self._loadingHtml(__('Loading available times...'), 'times'));
            }
            const availabilityRequest = $.ajax({
                url: yatoonData.ajax_url,
                type: 'POST',
                timeout: 22000,
                data: {
                    action:          'yatoon_get_available_times',
                    nonce:           yatoonData.nonce,
                    service_id:      activeSvc.id,
                    staff_id:        activeStaff ? activeStaff.id : 0,
                    gender_preference: self.pendingServices.length ? self._genderPreferenceFor(self.pendingServices[0]) : self._currentGenderPreference(),
                    all_gender_preferences: JSON.stringify(self.pendingServices.length ? self.pendingServices.map(row => self._genderPreferenceFor(row)) : [self._currentGenderPreference()]),
                    // Multi-staff intersection: all staff IDs + every selected
                    // variation, including add-ons, in appointment order.
                    all_staff_ids:    allStaffIds.length > 1 ? JSON.stringify(allStaffIds) : '',
                    all_option_ids:   allStaffIds.length > 1 ? JSON.stringify(allOptionIdsPerStaff) : '',
                    // Per-staff service IDs - used by backend as fallback when option variation lookup fails
	                    all_service_ids:  allStaffIds.length > 1 ? JSON.stringify(self.pendingServices.map(s => s.service ? s.service.id : 0)) : '',
	                    all_guest_labels: allStaffIds.length > 1 ? JSON.stringify(self.pendingServices.map(s => s.guestLabel || 'Me')) : '',
	                    all_durations:    allStaffIds.length > 1 ? JSON.stringify(self.pendingServices.map(s => self._serviceCatalogDuration(s))) : '',
                    // KEY FIX: Pass confirmed cart appointments' staff busy windows to backend.
                    // This lets the backend exclude already-occupied named staff when assigning
                    // "Any staff" slots - prevents booking unavailable staff when they're already booked.
                    // Format: [{staff_id, start_at, end_minutes}, ...]
                    cart_busy_staff: JSON.stringify(self._cartBusyWindows()),
                    cart_visits: JSON.stringify(self.bookingCart.filter(item => item.dateTime && item.dateTime.start_at).map(item => ({
                        start_at: item.dateTime.start_at,
                        services: (item.services || [{ service: item.service, options: item.options || [], staff: item.staff }]).map(row => ({
                            service_id: row.service.id, staff_id: Number(row.staff && row.staff.id) || 0, gender_preference: self._genderPreferenceFor(row),
                            option_ids: (row.options || []).map(option => option.id), guest_label: row.guestLabel || 'Me'
                        }))
                    }))),
                    date:            date,
                    // KEY: only send MAIN option IDs - addons don't have their own Square variation duration
                    option_ids:      mainOptionIds.length ? JSON.stringify(mainOptionIds) : '',
                    // Add-on option IDs - sent separately so backend can do multi-segment Square availability query
                    addon_option_ids: addonOptionIds.length ? JSON.stringify(addonOptionIds) : '',
                    // Add-on extra minutes - backend uses this to filter out slots that don't have
                    // enough buffer after the main service ends (e.g. Fill-in 40min + Remove 20min = 60min needed)
                    addon_duration:  addonOptionIds.length
                        ? activeOptions.filter(o => addonOptionIds.map(String).includes(String(o.id))).reduce((s, o) => s + (parseInt(o.duration) || 0), 0)
                        : 0,
                    // Total duration across ALL pending services (for latest-end-time cutoff on server)
                    total_duration: (function() {
                        if (self.pendingServices.length > 0) {
                            return self._durationByGuest(self.pendingServices).totalDuration;
                        }
                        return self._serviceDuration({ service: activeSvc, options: activeOptions, staff: activeStaff });
                    })()
                },
                success: function(response) {
                    if (isBackground && backgroundSeq !== self._externalDensitySeq) return;
                    if (!isBackground && requestSeq !== self._timesSeq) return;
                    const validTimesPayload = !!(response && response.success && response.data && Array.isArray(response.data.times));
                    const responseTimes = validTimesPayload ? response.data.times : [];
                    const visibleTimes = self._filterPastSlotsForDate(responseTimes, date);
                    if (isBackground) {
                        const confirmedUnavailable = !!(
                            response && response.data && response.data.no_availability
                        ) || validTimesPayload;
                        self._updateDateAvailabilityMeter(
                            date,
                            visibleTimes.length > 0 ? visibleTimes.length : (confirmedUnavailable ? 0 : null)
                        );
                        return;
                    }
                    if (visibleTimes.length > 0) {
                        self._updateDateAvailabilityMeter(date, visibleTimes.length);
                        // Availability conflict checks
                        // SMART BUSY-WINDOW CALCULATION
                        //
                        // For each service in the NEW appointment (pendingServices):
                        //   - Named staff (id != 0): their time window is [slotStart + offset, + dur].
                        //     If that window overlaps a busy entry in the cart ->show busy warning.
                        //   - Any staff (id == 0): check if AT LEAST ONE eligible staff member is
                        //     free during [slotStart + offset, + dur]. If yes ->slot is available
                        //     (no busy warning). Only show busy if ALL eligible staff are occupied.
                        //
                        // "Busy" in the cart means a named staff member has a confirmed service
                        // in Appointment 1 that overlaps the candidate window.
                        // Availability conflict checks

                        // Step 1: Build a map of every named staff's busy intervals from the cart.
                        // staffBusyMap[staffId] = [{startMs, endMs}, ...]
                        // Reserve only a resolved employee; local mode jointly plans the cart.
                        const staffBusyMap = {};
                        self._cartBusyWindows().forEach(window => {
                            const startMs = new Date(window.start_at).getTime();
                            if (!staffBusyMap[window.staff_id]) staffBusyMap[window.staff_id] = [];
                            staffBusyMap[window.staff_id].push({ startMs, endMs: startMs + window.duration * 60000 });
                        });

                        // Helper: does a candidate window [wStart, wEnd) overlap any busy interval for staffId?
                        function _isBusy(staffId, wStartMs, wEndMs) {
                            const intervals = staffBusyMap[Number(staffId)] || [];
                            return intervals.some(function(iv) {
                                return wStartMs < iv.endMs && wEndMs > iv.startMs;
                            });
                        }

                        // Step 2: Build per-service window descriptors for the NEW appointment.
                        // newSvcWindows[i] = { staffId, offsetMs, durationMs, eligibleStaffIds, label }
                        const newSvcWindows = [];
                        if (self.pendingServices.length > 0) {
                            const offsets = self._serviceOffsetsByGuest(self.pendingServices);
                            self.pendingServices.forEach(function(ps) {
                                const dur = self._serviceDuration(ps);
                                const staffId = (ps.staff && ps.staff.id) ? Number(ps.staff.id) : 0;
                                newSvcWindows.push({
                                    staffId:          staffId,
                                    offsetMs:         offsets.shift() * 60000,
                                    durationMs:       dur * 60000,
                                    eligibleStaffIds: ps.eligibleStaffIds || [],
                                    label:            staffId !== 0 ? self.getFirstName(ps.staff.name) : self._genderAnyName('any')
                                });
                            });
                        } else if (self.selectedService) {
                            // Single-service (no pendingServices yet)
                            const dur = self._serviceDuration({ service: self.selectedService, options: self.selectedOptions || [], staff: self.selectedStaff });
                            const staffId = (self.selectedStaff && self.selectedStaff.id) ? Number(self.selectedStaff.id) : 0;
                            newSvcWindows.push({
                                staffId:          staffId,
                                offsetMs:         0,
                                durationMs:       dur * 60000,
                                eligibleStaffIds: (self.selectedService && self.selectedService._eligibleStaffIds) || [],
                                label:            staffId !== 0 ? self.getFirstName(self.selectedStaff.name) : self._genderAnyName('any')
                            });
                        }

                        // Legacy: namedStaffInNew kept for the cart-item time-overlap guard below
                        const namedStaffInNew = newSvcWindows.filter(w => w.staffId !== 0).map(w => w.staffId);
                        // busyWindows kept for compatibility with click handler (data-busy-staff-ids)
                        const busyWindows = []; // populated in slot loop below via _isBusy()

                        const newDurForRender = Math.max(1, (function() {
                            if (self.pendingServices.length > 0) {
                                return self._durationByGuest(self.pendingServices).totalDuration;
                            }
                            return self._serviceDuration({ service: self.selectedService, options: self.selectedOptions || [], staff: self.selectedStaff });
                        })());

                        let html = '<div class="sbs-time-groups">';
                        let currentBucket = '';
                        visibleTimes.forEach(function(time) {
                            const slotStartMs = new Date(time.start_at).getTime();
                            const bucket = self._timeBucket(time.display, time.start_at, time.time);
                            if (bucket !== currentBucket) {
                                if (currentBucket) html += '</div>';
                                currentBucket = bucket;
                                html += `<div class="sbs-time-group"><div class="sbs-time-group-title">${bucket}</div>`;
                            }

                            // -- Evaluate each service window in the new appointment ----------
                            // For named staff: conflict if their window overlaps any cart busy interval.
                            // For Any staff:   conflict only if ALL eligible staff are busy ->slot blocked.
                            //                  If some are free ->slot is fine, system assigns a free one.
                            const warningLabels    = []; // visible "staff busy" hints (named staff only)
                            const conflictStaffIds = []; // staff IDs to pass to click handler
                            let   hardBlock        = false; // true = ALL eligible staff busy ->truly unavailable

                            (response.data.mode === 'local' ? [] : newSvcWindows).forEach(function(sw) {
                                const wStartMs = slotStartMs + sw.offsetMs;
                                const wEndMs   = wStartMs + sw.durationMs;

                                if (sw.staffId !== 0) {
                                    // -- Named staff ----------------------------------------
                                    if (_isBusy(sw.staffId, wStartMs, wEndMs)) {
                                        const label = sw.label + ' busy (Appt 1)';
                                        warningLabels.push(label);
                                        conflictStaffIds.push(sw.staffId);
                                    }
                                } else {
                                    // -- Any staff ------------------------------------------
                                    // Check each eligible staff member.
                                    // If at least one is free ->no problem (slot stays open).
                                    // If none are free ->hard block (show as unavailable).
                                    let eligible = sw.eligibleStaffIds;

                                    // BUGFIX: If eligibleStaffIds is empty (not yet populated),
                                    // fall back to every staff member tracked in staffBusyMap.
                                    // This prevents skipping the conflict check entirely when
                                    // only one staff is working on that day.
                                    if (eligible.length === 0) {
                                        eligible = Object.keys(staffBusyMap).map(Number);
                                    }
                                    if (eligible.length === 0) return; // truly no data ->skip

                                    const freeStaff  = eligible.filter(sid => !_isBusy(sid, wStartMs, wEndMs));
                                    const busyStaff  = eligible.filter(sid =>  _isBusy(sid, wStartMs, wEndMs));

                                    if (freeStaff.length === 0) {
                                        // All eligible staff busy ->genuinely no one available
                                        hardBlock = true;
                                        warningLabels.push(__('All staff busy (Appt 1)'));
                                    }
                                    // Some busy but others free ->no warning needed; system will pick a free one
                                }
                            });

                            if (hardBlock) {
                                html += `<div class="sbs-time-slot sbs-time-slot-unavail" role="button" tabindex="-1" data-time="${time.time}" data-start-at="${self._esc(time.start_at)}" title="${self._esc(__('No staff available at this time'))}" aria-disabled="true">
                                    <span class="sbs-slot-time">${self._esc(time.display)}</span>
                                    <span class="sbs-slot-tag unavail">Unavailable</span>
                                </div>`;
                            } else if (warningLabels.length > 0) {
                                const combinedLabel = warningLabels.join(', ');
                                const staffIdsAttr  = conflictStaffIds.join(',');
                                html += `<div class="sbs-time-slot sbs-time-slot-busy" role="button" tabindex="0" aria-pressed="false" data-time="${time.time}" data-start-at="${self._esc(time.start_at)}" data-busy="${combinedLabel}" data-busy-staff-ids="${staffIdsAttr}" title="${combinedLabel} - tap to reassign">
                                    <span class="sbs-slot-time">${self._esc(time.display)}</span>
                                    <span class="sbs-slot-tag busy">Reassign</span>
                                </div>`;
                            } else {
                                const staffMapAttr = (time.staff_map ? ` data-staff-map='${self._esc(JSON.stringify(time.staff_map))}'` : '')
                                    + (time.local_staff_map ? ` data-local-staff-map='${self._esc(JSON.stringify(time.local_staff_map))}'` : '')
                                    + (time.cart_local_staff_maps ? ` data-cart-local-staff-maps='${self._esc(JSON.stringify(time.cart_local_staff_maps))}'` : '');
                                html += `<div class="sbs-time-slot" role="button" tabindex="0" aria-pressed="false" data-time="${time.time}" data-start-at="${self._esc(time.start_at)}"${staffMapAttr}>
                                    <span class="sbs-slot-time">${self._esc(time.display)}</span>
                                    <span class="sbs-slot-check" aria-hidden="true">&#10003;</span>
                                </div>`;
                            }
                        });
                        if (currentBucket) html += '</div>';
                        html += '</div>';
                        container.html(html);
                        self._renderNextOpenings(visibleTimes, date);
                        $('#sbs-sync-status').html(visibleTimes.length + ' times available from Square');
                        self._announceTimesStatus(__('Found %d available times.').replace('%d', visibleTimes.length));
                    } else {
                        const confirmedUnavailable = !!(
                            response && response.data && response.data.no_availability
                        ) || validTimesPayload;
                        self._updateDateAvailabilityMeter(date, confirmedUnavailable ? 0 : null);
                        // Server said no availability (could be early fast-return)
                        const msg = responseTimes.length > 0
                            ? __('No remaining available times today.')
                            : ((response && response.data && response.data.message) ? response.data.message : null);
                        $('#sbs-next-openings').hide().empty();
                        const lookupFailed = !confirmedUnavailable;
                        container.html(self._noTimesHtml(msg, date, lookupFailed ? 'error' : ''));
                        $('#sbs-sync-status').html('');
                        self._announceTimesStatus(msg || __('No available times found for this date.'));
                    }
                },
                error: function(xhr, status) {
                    if (isBackground && backgroundSeq !== self._externalDensitySeq) return;
                    if ((!isBackground && requestSeq !== self._timesSeq) || status === 'abort') return;
                    // One quiet retry when the connection or server fails fast (a slow timeout is not retried).
                    if (!isBackground && status !== 'timeout' && (!xhr || xhr.status === 0 || xhr.status >= 500) && (Date.now() - (self._timesRetryAt || 0)) > 20000) {
                        self._timesRetryAt = Date.now();
                        self._loadAvailableTimesNow(date);
                        return;
                    }
                    // Check if it's a timeout or a real error with a clean message
                    let isNoAvail = false;
                    let errMsg = null;
                    if (status === 'timeout') {
                        errMsg = __('Network timeout while checking availability.');
                    } else {
                        try {
                            const r = JSON.parse(xhr.responseText);
                            if (r && r.data && r.data.message) {
                                errMsg = r.data.message;
                                isNoAvail = !!(r.data && r.data.no_availability);
                            }
                        } catch(e) {}
                    }
                    if (!errMsg) errMsg = __('Request failed while checking availability.');
                    // A transport/provider error is not proof that the day is
                    // full. Only paint a zero when the server explicitly says
                    // this is a real no-availability result.
                    self._updateDateAvailabilityMeter(date, isNoAvail ? 0 : null);
                    if (isBackground) return;
                    container.html(self._noTimesHtml(errMsg, date, isNoAvail ? '' : 'error'));
                    $('#sbs-next-openings').hide().empty();
                    $('#sbs-sync-status').html('');
                    self._announceTimesStatus(errMsg);
                },
                complete: function() {
                    if (!isBackground && requestSeq === self._timesSeq && self._timesRequest && self._timesRequest.readyState === 4) {
                        self._timesRequest = null;
                    }
                }
            });
            if (!isBackground) self._timesRequest = availabilityRequest;
            return availabilityRequest;
        },

        _renderNextOpenings(times, date) {
            const self = this;
            const $wrap = $('#sbs-next-openings');
            if (!$wrap.length) return;
            if (!Array.isArray(times) || times.length === 0) { $wrap.hide().empty(); return; }

            const openTimes = times.filter(function(time) {
                return time && time.display && time.start_at;
            }).slice(0, 3);
            if (openTimes.length === 0) {
                $wrap.hide().empty();
                return;
            }

            const dateParts = String(date || '').split('-');
            let dateLabel = __('Selected date');
            if (dateParts.length === 3) {
                const dateObj = new Date(dateParts[0], dateParts[1] - 1, dateParts[2]);
                dateLabel = dateObj.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, { weekday: 'short', month: 'short', day: 'numeric' });
            }

            const chips = openTimes.map(function(time, index) {
                return `<button type="button" class="sbs-next-opening-chip" data-start-at="${self._esc(time.start_at)}" data-time="${self._esc(time.time || '')}">
                    <strong>${self._esc(time.display)}</strong>
                </button>`;
            }).join('');

            $wrap.html(`
                <div class="sbs-next-openings-head">
                    <span>${__('Recommended openings')}</span>
                </div>
                <div class="sbs-next-openings-list">${chips}</div>
            `).show();
        },

        _availabilityLevel(count) {
            if (count === null || typeof count === 'undefined') return 'checking';
            if (count <= 0) return 'none';
            if (count < 4) return 'low';
            if (count < 8) return 'medium';
            return 'high';
        },

        /**
         * 4.6.2: fullness classes for a day cell, on top of the density meter.
         *
         * The meter bar alone is a fine secondary cue but a poor primary one -
         * it is small, and at density 0 an empty bar looks identical to "not
         * loaded yet". These give the stylesheet something unambiguous to hang
         * a "sold out" / "almost gone" treatment on. Class names only; the
         * visual design lives in the CSS, which is owned elsewhere.
         *
         * @param {number|null|undefined} count
         * @returns {string[]}
         */
        _dayFullnessClasses(count) {
            if (count === null || typeof count === 'undefined') return [];
            if (count <= 0) return ['sbs-day-full'];
            if (count < 4)  return ['sbs-day-busy'];
            return [];
        },

        /**
         * 4.6.2: accessible name for a date button.
         *
         * The week view rendered "Sep / Mon / 5" as three separate spans, so a
         * screen reader announced the button as "Sep Mon 5" with no year, and
         * the month view announced a bare "5". Neither said anything about
         * availability, which is the one fact the button exists to convey - a
         * blind customer had to open every day to find out it was full.
         *
         * @param {string}                dateStr Y-m-d.
         * @param {number|null|undefined} count   Remaining slots, if known.
         */
        _dateButtonAriaLabel(dateStr, count) {
            const parts = String(dateStr || '').split('-').map(Number);
            let dateLabel = String(dateStr || '');
            if (parts.length === 3 && !parts.some(isNaN)) {
                const d = new Date(parts[0], parts[1] - 1, parts[2]);
                dateLabel = d.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, { year: 'numeric', month: 'long', day: 'numeric' });
            }
            if (count === null || typeof count === 'undefined') {
                return dateLabel;
            }
            const availability = count > 0
                // Translators: %d is the number of bookable time slots left.
                ? __('%d time slots available').replace('%d', count)
                : __('Fully booked');
            return `${dateLabel}, ${availability}`;
        },

        _updateDateAvailabilityMeter(date, count) {
            if (!date) return;
            this._dateAvailability[date] = count;
            const level = this._availabilityLevel(count);
            const known = !(count === null || typeof count === 'undefined');
            const fullnessClasses = this._dayFullnessClasses(count);
            const $buttons = $(`.sbs-day-button[data-date="${date}"]`);
            $buttons
                .removeClass('sbs-availability-checking sbs-availability-none sbs-availability-low sbs-availability-medium sbs-availability-high')
                // 4.6.2: clear BOTH fullness classes before re-applying, so a day
                // that refills (staff swapped, cart item removed) drops its stale
                // "sold out" styling instead of keeping it for the session.
                .removeClass('sbs-day-full sbs-day-busy')
                .addClass(`sbs-availability-${level}`)
                .attr('data-availability-count', known ? count : '')
                // 4.6.2: this used to APPEND the availability phrase to whatever
                // aria-label was already there and strip the previous phrase with
                // a regex of hardcoded English. Under any translation the regex
                // missed, so the label grew a new clause on every refresh
                // ("Mon 5, 3 times available, 0 times available, ..."). Build the
                // whole label from the date and the count instead.
                .attr('aria-label', this._dateButtonAriaLabel(date, known ? count : null));
            if (fullnessClasses.length) $buttons.addClass(fullnessClasses.join(' '));
        },

        // -- 4.6.2: calendar availability density --------------------------------
        //
        // _dateAvailability was only ever written for the ONE day whose slots had
        // just been fetched (see the _updateDateAvailabilityMeter calls inside
        // _loadAvailableTimesNow), so the .sbs-date-availability-meter bars that
        // the week and month views already render were blank on every other cell.
        // The customer had to open days one at a time to discover which had
        // openings, and two or three misses in a row is a classic abandonment
        // point.
        //
        // The server exposes yatoon_get_availability_density, which answers a
        // whole visible range in one call. These methods batch-fetch the range,
        // fill _dateAvailability, and paint the cells that are already on screen.
        //
        // This is an ENHANCEMENT, not a requirement: every failure path is silent
        // and simply leaves the calendar looking exactly as it did in 4.6.1.
        // Never toast an error from this code - the customer did not ask for the
        // heat map and cannot act on its failure.

        /**
         * Service ids the density query should account for.
         * The endpoint caps at 5, so cap here too rather than shipping ids the
         * server will silently drop.
         */
        _densityServiceIds() {
            const ids = [];
            const push = (id) => {
                const n = parseInt(id, 10);
                if (n > 0 && ids.indexOf(n) === -1) ids.push(n);
            };
            (this.pendingServices || []).forEach((ps) => { if (ps && ps.service) push(ps.service.id); });
            if (this.selectedService) push(this.selectedService.id);
            return ids.slice(0, 5);
        },

        /**
         * Staff id to scope the density query to.
         *
         * Only meaningful when the whole visit is with one named person. With
         * several different staff, or with "Any staff" (id 0), send 0 and let the
         * server answer for the salon - a per-staff number would be wrong for at
         * least one of the services in the basket.
         */
        _densityStaffId() {
            const pending = this.pendingServices || [];
            if (pending.length > 0) {
                const ids = pending
                    .map((ps) => (ps && ps.staff ? parseInt(ps.staff.id, 10) || 0 : 0))
                    .filter((id) => id > 0);
                return (ids.length === pending.length && new Set(ids).size === 1) ? ids[0] : 0;
            }
            return this.selectedStaff ? (parseInt(this.selectedStaff.id, 10) || 0) : 0;
        },

        /**
         * The Y-m-d range currently on screen, or null when none is visible.
         *
         * Month view is capped at 31 days by construction. The server truncates
         * anything longer, and a truncated answer would silently leave the tail
         * of the grid blank, so never send more than that.
         */
        _visibleDateRange() {
            const fmt = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
            let start = null;
            let end   = null;

            if ($('.sbs-month-view').hasClass('active') && this._monthDate) {
                const y = this._monthDate.getFullYear();
                const m = this._monthDate.getMonth();
                start = new Date(y, m, 1);
                end   = new Date(y, m + 1, 0);
            } else if (this._weekStart) {
                start = new Date(this._weekStart);
                end   = new Date(this._weekStart);
                end.setDate(end.getDate() + 6);
            } else {
                return null;
            }
            start.setHours(0, 0, 0, 0);
            end.setHours(0, 0, 0, 0);

            // Past days are disabled in both views, so asking about them only
            // buys the server work nobody will look at.
            const today = ysSiteNow();
            today.setHours(0, 0, 0, 0);
            if (end < today) return null;
            if (start < today) start = today;

            const maxEnd = new Date(start);
            maxEnd.setDate(maxEnd.getDate() + 30); // 31 days inclusive
            if (end > maxEnd) end = maxEnd;

            return { start: fmt(start), end: fmt(end) };
        },

        /**
         * Square/Vagaro cannot use the local schedule-density shortcut. Query
         * the same authoritative endpoint used by a date click for every date
         * currently on screen, with bounded concurrency so Step 4 becomes
         * accurate without sending a burst of provider requests.
         */
        _preloadExternalAvailabilityDensity() {
            const self = this;
            const dates = [];
            const $visibleCalendar = $('.sbs-month-view').hasClass('active')
                ? $('.sbs-month-view')
                : $('.sbs-week-view');
            $visibleCalendar.find('.sbs-day-button[data-date]:not(.disabled)').each(function() {
                const date = String($(this).data('date') || '');
                if (date && dates.indexOf(date) === -1) dates.push(date);
            });
            if (!dates.length) return;
            // 4.9.1: three or more "Any professional" services cost dozens of Square searches per day, so
            // warm only the next week in the background; any other day still loads as soon as it is tapped.
            const anyCount = (self.pendingServices || []).filter(function(row) { return !(row.staff && Number(row.staff.id)); }).length;
            if (anyCount >= 3 && dates.length > 7) dates.length = 7;

            self._externalDensitySeq++;
            const seq = self._externalDensitySeq;
            (self._externalDensityRequests || []).forEach(function(req) {
                if (req && req.readyState !== 4 && typeof req.abort === 'function') {
                    try { req.abort(); } catch(e) {}
                }
            });
            self._externalDensityRequests = [];

            const queue = dates.slice();
            const worker = function() {
                if (seq !== self._externalDensitySeq || !queue.length) return;
                // 4.9.0: the day the customer tapped goes first; background days wait for it.
                if (self._timesRequest && self._timesRequest.readyState !== 4) { setTimeout(worker, 400); return; }
                const date = queue.shift();
                const req = self._loadAvailableTimesNow(date, { seq: seq });
                if (!req || typeof req.always !== 'function') {
                    worker();
                    return;
                }
                self._externalDensityRequests.push(req);
                req.always(function() {
                    self._externalDensityRequests = self._externalDensityRequests.filter(function(active) {
                        return active !== req;
                    });
                    worker();
                });
            };

            // Two concurrent lookups keep a week quick while protecting the
            // provider and the public 60-requests/minute availability limit.
            for (let i = 0; i < Math.min(2, queue.length); i++) worker();
        },

        /**
         * Fetch the density for the visible range and paint it.
         *
         * @param {boolean} force Re-fetch even when the request key is unchanged
         *                        (staff swap, cart edit - same dates, new answer).
         */
        loadAvailabilityDensity(force) {
            const self = this;
            if (typeof yatoonData === 'undefined' || !yatoonData || !yatoonData.ajax_url) return;

            const serviceIds = self._densityServiceIds();
            if (!serviceIds.length) return;      // nothing chosen yet - nothing to ask about
            const range = self._visibleDateRange();
            if (!range) return;

            const staffId    = self._densityStaffId();
            const locationId = parseInt(yatoonData.locationId, 10) || 0;
            const key = [range.start, range.end, staffId, locationId, serviceIds.join(','), JSON.stringify(self.pendingServices.map(row => self._genderPreferenceFor(row))), self._currentGenderPreference()].join('|');
            // Week/month prev-next and the view toggle can all re-ask for a range
            // that is already painted. Skip the round trip unless the caller knows
            // the answer changed.
            if (!force && key === self._densityKey) return;
            self._densityKey = key;

            // Same supersede pattern as the options/staff/times lookups: bump a
            // sequence number, abort whatever is still in flight, and drop any
            // response that is no longer the newest. Without it, paging quickly
            // through months repaints the grid with a stale month's numbers.
            const requestSeq = ++self._densitySeq;
            if (self._densityRequest && self._densityRequest.readyState !== 4) {
                try { self._densityRequest.abort(); } catch (e) {}
            }

            self._densityRequest = $.ajax({
                url: yatoonData.ajax_url,
                type: 'POST',
                timeout: 20000,
                data: {
                    action:      'yatoon_get_availability_density',
                    nonce:       yatoonData.nonce,
                    start_date:  range.start,
                    end_date:    range.end,
                    staff_id:    staffId,
                    gender_preference: self.pendingServices.length ? self._genderPreferenceFor(self.pendingServices[0]) : self._currentGenderPreference(),
                    all_gender_preferences: JSON.stringify(self.pendingServices.length ? self.pendingServices.map(row => self._genderPreferenceFor(row)) : [self._currentGenderPreference()]),
                    location_id: locationId,
                    service_ids: serviceIds.join(',')
                },
                success: function(response) {
                    if (requestSeq !== self._densitySeq) return;
                    if (!response || !response.success || !response.data || !response.data.density) {
                        // A refusal still arrives as HTTP 200 (wp_send_json_error),
                        // e.g. the endpoint's public rate limit. Forget the cached
                        // key so the next navigation retries instead of treating
                        // this range as permanently answered.
                        self._densityKey = '';
                        return;
                    }
                    // Square and Vagaro do not support the inexpensive local
                    // density scan. Proactively run their authoritative live
                    // lookup for every visible date instead of showing unknown
                    // dates as full or waiting for individual taps.
                    if (response.data.supported === false) {
                        self._preloadExternalAvailabilityDensity();
                        return;
                    }
                    const density = response.data.density;
                    Object.keys(density).forEach(function(dateStr) {
                        const count = parseInt(density[dateStr], 10);
                        if (isNaN(count)) return;
                        self._dateAvailability[dateStr] = count;
                    });
                    self._applyDensityToCalendar();
                },
                error: function() {
                    // Silent by design. A missing heat map is a cosmetic loss; an
                    // error toast mid-booking is a reason to leave. Clear the
                    // cached key so the next navigation retries rather than
                    // trusting a fetch that never landed.
                    if (requestSeq === self._densitySeq) self._densityKey = '';
                },
                complete: function() {
                    if (requestSeq === self._densitySeq && self._densityRequest && self._densityRequest.readyState === 4) {
                        self._densityRequest = null;
                    }
                }
            });
        },

        /**
         * 4.6.2: paint _dateAvailability onto the day buttons already in the DOM.
         *
         * Deliberately NOT a re-render of the week/month view: those functions
         * rebuild their HTML from scratch and would drop the .selected class off
         * the customer's chosen day (and with it the highlight next to the slot
         * list they are reading). Updating attributes in place keeps selection,
         * focus and scroll position intact. Freshly rendered views pick the same
         * data up on their own, because both read _dateAvailability while
         * building each cell.
         */
        _applyDensityToCalendar() {
            const self = this;
            $('.sbs-day-button[data-date]').each(function() {
                const $btn = $(this);
                const date = String($btn.attr('data-date') || '');
                if (!date || !Object.prototype.hasOwnProperty.call(self._dateAvailability, date)) return;
                const count = self._dateAvailability[date];
                if (count === null || typeof count === 'undefined') return;
                const fullness = self._dayFullnessClasses(count);
                $btn
                    .removeClass('sbs-availability-checking sbs-availability-none sbs-availability-low sbs-availability-medium sbs-availability-high')
                    .removeClass('sbs-day-full sbs-day-busy')
                    .addClass('sbs-availability-' + self._availabilityLevel(count))
                    .attr('data-availability-count', count)
                    .attr('aria-label', self._dateButtonAriaLabel(date, count));
                if (fullness.length) $btn.addClass(fullness.join(' '));
            });
        },

        _availabilitySelectionKey() {
            const services = this.pendingServices && this.pendingServices.length
                ? this.pendingServices
                : (this.selectedService ? [{ service: this.selectedService, options: this.selectedOptions || [], staff: this.selectedStaff }] : []);
            return services.map((item) => {
                const svc = item.service ? item.service.id : 0;
                const staff = item.staff ? item.staff.id : 0;
                const opts = (item.options || []).map(o => o.id).sort().join(',');
                return [svc, staff, opts].join(':');
            }).join('|');
        },

        _isTodayDate(dateStr) {
            if (!dateStr) return false;
            const now = ysSiteNow();
            const today = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
            return String(dateStr) === today;
        },

        _filterPastSlotsForDate(times, dateStr) {
            if (!Array.isArray(times) || !times.length) return [];
            if (!this._isTodayDate(dateStr)) return times;
            const nowMs = Date.now();
            return times.filter(function(time) {
                if (!time || !time.start_at) return true;
                const slotMs = new Date(time.start_at).getTime();
                return isNaN(slotMs) || slotMs > nowMs;
            });
        },

        _dateLabel(dateStr) {
            if (!dateStr) return 'this date';
            const parts = String(dateStr).split('-').map(Number);
            if (parts.length !== 3 || parts.some(isNaN)) return 'this date';
            const d = new Date(parts[0], parts[1] - 1, parts[2]);
            if (this._isTodayDate(dateStr)) return __('Today');
            return d.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, { weekday: 'short', month: 'short', day: 'numeric' });
        },

        // -- Find next available date and jump straight to it ------------------
        // $btn: the jQuery "Go to next available" button (for loading state).
        _findAndGoNextAvailable($btn) {
            const self = this;

            // Build request params - pendingServices (multi) takes priority
            let serviceId = 0, staffId = 0, optionIds = '';
            let allStaffIds = '', allOptionIdsPerStaff = '';

            if (self.pendingServices && self.pendingServices.length > 0) {
                const pending        = self.pendingServices;
                serviceId            = pending[0].service ? pending[0].service.id : 0;
                staffId              = pending[0].staff   ? pending[0].staff.id   : 0;
                optionIds            = JSON.stringify(pending[0].options.map(o => o.id));
                allStaffIds          = JSON.stringify(pending.map(s => s.staff ? s.staff.id : 0));
                allOptionIdsPerStaff = JSON.stringify(pending.map(s => s.options.map(o => o.id)));
                var allGuestLabels   = JSON.stringify(pending.map(s => s.guestLabel || 'Me'));
            } else {
                serviceId = self.selectedService ? self.selectedService.id : 0;
                staffId   = self.selectedStaff   ? self.selectedStaff.id   : 0;
                // KEY: only main (non-addon) options for Square availability query
                const mainOpts = self.selectedOptions ? self.selectedOptions.filter(o => !o.is_addon) : [];
                optionIds = mainOpts.length ? JSON.stringify(mainOpts.map(o => o.id)) : '';
                var allGuestLabels = '';
            }

            if (!serviceId) return;

            // "From" date = currently selected day, or today
            let fromDate = $('.sbs-day-button.selected').data('date') || $('.sbs-day-button.active').data('date');
            if (!fromDate) {
                const t = ysSiteNow();
                fromDate = `${t.getFullYear()}-${String(t.getMonth()+1).padStart(2,'0')}-${String(t.getDate()).padStart(2,'0')}`;
            }

            // Show spinner on button
            if ($btn && $btn.length) {
                $btn.prop('disabled', true).html(__('Searching...'));
            }

            $.ajax({
                url:     yatoonData.ajax_url,
                type:    'POST',
                timeout: 45000,
                data: {
                    action:         'yatoon_get_next_available',
                    nonce:          yatoonData.nonce,
                    service_id:     serviceId,
                    staff_id:       staffId,
                    gender_preference: self.pendingServices.length ? self._genderPreferenceFor(self.pendingServices[0]) : self._currentGenderPreference(),
                    all_gender_preferences: JSON.stringify(self.pendingServices.length ? self.pendingServices.map(row => self._genderPreferenceFor(row)) : [self._currentGenderPreference()]),
                    from_date:      fromDate,
                    option_ids:     optionIds,
                    all_staff_ids:  allStaffIds,
                    all_service_ids: JSON.stringify(self.pendingServices.length ? self.pendingServices.map(row => row.service.id) : [serviceId]),
                    all_option_ids: allOptionIdsPerStaff,
                    all_guest_labels: allGuestLabels,
                    addon_duration: (function() {
                        const opts = self.pendingServices && self.pendingServices.length > 0
                            ? self.pendingServices[0].options
                            : (self.selectedOptions || []);
                        return opts.filter(o => o.is_addon).reduce((s, o) => s + (parseInt(o.duration) || 0), 0);
                    })(),
                    total_duration: (function() {
                        if (self.pendingServices && self.pendingServices.length > 0) {
                            return self._durationByGuest(self.pendingServices).totalDuration;
                        }
                        return self._serviceDuration({ service: self.selectedService, options: self.selectedOptions || [], staff: self.selectedStaff });
                    })()
                },
                success: function(response) {
                    if ($btn && $btn.length) $btn.prop('disabled', false).html(__('Find next opening'));

                    if (response.success && response.data.date) {
                        const nextDate = response.data.date; // e.g. "2026-03-05"
                        self._showToast(__('Next opening found. Choose a time below.'), 'success');

                        // Directly jump the week view to the week containing nextDate,
                        // then select that day and load its times - no repeated clicking.
                        const parts  = nextDate.split('-');
                        const target = new Date(parseInt(parts[0]), parseInt(parts[1]) - 1, parseInt(parts[2]));
                        target.setHours(0, 0, 0, 0);

                        // Set _weekStart directly to the target date so today's/next date is visible first.
                        const targetWeekSunday = new Date(target);

                        if (self._weekStart && self._renderWeekView) {
                            // Direct jump: set week, re-render, then select the day
                            self._weekStart.setTime(targetWeekSunday.getTime());
                            self._renderWeekView();
                            // After render, select the day button and load times
                            const $dayBtn = $(`.sbs-day-button[data-date="${nextDate}"]`);
                            if ($dayBtn.length) {
                                $('.sbs-day-button').removeClass('selected').attr('aria-pressed', 'false');
                                $dayBtn.addClass('selected').attr('aria-pressed', 'true');
                                self.loadAvailableTimes(nextDate, true);
                            } else {
                                // Fallback: load times directly
                                self.loadAvailableTimes(nextDate, true);
                            }
                        } else {
                            // Fallback: click-based navigation
                            let safetyLimit = 26;
                            const _navigate = function() {
                                const $dayBtn = $(`.sbs-day-button[data-date="${nextDate}"]`);
                                if ($dayBtn.length) {
                                    $('.sbs-day-button').removeClass('selected').attr('aria-pressed', 'false');
                                    $dayBtn.addClass('selected').attr('aria-pressed', 'true');
                                    self.loadAvailableTimes(nextDate, true);
                                } else if (safetyLimit-- > 0) {
                                    const $last = $('.sbs-day-button').last();
                                    ($last.data('date') < nextDate ? $('.sbs-week-next') : $('.sbs-week-prev')).trigger('click');
                                    setTimeout(_navigate, 300);
                                } else {
                                    self.loadAvailableTimes(nextDate, true);
                                }
                            };
                            setTimeout(_navigate, 100);
                        }
                    } else {
                        // Nothing in the next 60 days
                        if ($btn && $btn.length) $btn.prop('disabled', false).text(__('No availability found'));
                        self._showToast(__('No upcoming openings found. Join the waitlist and the salon can notify you when a spot opens.'), 'info');
                    }
                },
                error: function() {
                    if ($btn && $btn.length) $btn.prop('disabled', false).html(__('Find next opening'));
                }
            });
        },

        _noTimesHtml(msg, dateStr, state) {
            const rawMsg = String(msg || '').trim();
            const lower = rawMsg.toLowerCase();
            const isNetwork = lower.includes('network') || lower.includes('timeout') || lower.includes('request failed');
            const isConnection = state === 'error' || lower.includes('square') || lower.includes('vagaro') || lower.includes('connection') || /\bapi\b/.test(lower);
            const isClosed = lower.includes('closed') || lower.includes('passed') || lower.includes('business hours');
            const pendingStaff = this.pendingServices && this.pendingServices.length
                ? this.pendingServices.map(service => service.staff).filter(Boolean)
                : [];
            const specificStaff = pendingStaff.filter(staff => parseInt(staff.id, 10) !== 0);
            const uniqueStaffNames = [...new Set(specificStaff.map(staff => staff.name))];
            const effectiveStaff = this.pendingServices && this.pendingServices.length
                ? (uniqueStaffNames.length === 1 ? specificStaff[0] : null)
                : this.selectedStaff;
            const isAnyProfessional = this.pendingServices && this.pendingServices.length
                ? pendingStaff.length === this.pendingServices.length && pendingStaff.every(staff => parseInt(staff.id, 10) === 0)
                : !!effectiveStaff && parseInt(effectiveStaff.id, 10) === 0;
            const staffName = effectiveStaff && !isAnyProfessional ? this.getFirstName(effectiveStaff.name) : null;
            const serviceName = this.selectedService && this.selectedService.name ? this.selectedService.name : __('your appointment');
            const pendingCount = this.pendingServices ? this.pendingServices.length : 0;
            const serviceLabel = pendingCount > 1 ? __('your appointment') : serviceName;
            const dateLabel = this._dateLabel(dateStr);

            let label = __('No times found');
            let headline = rawMsg || __('No available times for %s.').replace('%s', dateLabel);
            const legacyHelp = ['Try another date, choose another staff member, or text us and we can help.', 'Try another date, choose another staff member, edit your services, or text us and we can help.'];
            let subtext = yatoonData.availabilityHelp && !legacyHelp.includes(yatoonData.availabilityHelp)
                ? yatoonData.availabilityHelp : __('Try another date or choose a different %s.').replace('%s', this._staffTitle('singular'));

            if (isNetwork) {
                label = __('Network error');
                headline = __('We could not load times just now.');
                subtext = __('Check your connection and try again.');
            } else if (isConnection) {
                label = __('Unable to load times');
                headline = __('We could not load times just now.');
                subtext = __('Please try again in a moment.');
            } else if (staffName) {
                label = __('Staff unavailable');
                headline = __('%1$s has no availability %2$s.').replace('%1$s', staffName).replace('%2$s', dateLabel);
            } else if (!isClosed) {
                label = __('No availability');
                headline = __('No available times for %1$s %2$s.').replace('%1$s', serviceLabel).replace('%2$s', dateLabel);
            }

            const chooseStaffBtn = isAnyProfessional
                ? ''
                : (staffName || specificStaff.length > 0)
                    ? `<button type="button" class="sbs-try-other-staff">${this._esc(__('Choose another %s').replace('%s', this._staffTitle('singular')))}</button>`
                    : `<button type="button" class="sbs-availability-choose-staff">${this._esc(this._staffSelectHeading('Choose'))}</button>`;
            const canJoinWaitlist = yatoonData.waitlistEnabled && !isNetwork && !isConnection && !isClosed;
            const waitlistBtn = canJoinWaitlist
                ? `<button type="button" class="sbs-join-waitlist">${this._esc(__('Join Waitlist'))}</button>`
                : '';
            const canTextUs = yatoonData.textUsEnabled
                && (document.getElementById('sbs-text-us-btn') || document.getElementById('sbs-text-us-modal') || document.getElementById('yatoon-concierge-launcher'));
            const textUsBtn = canTextUs
                ? `<button type="button" class="sbs-text-us-inline">${this._esc(__('Text us'))}</button>`
                : '';

            const primaryAction = isNetwork || isConnection
                ? `<button type="button" class="sbs-retry-load" data-load="times" data-date="${this._esc(dateStr)}">${this._esc(__('Try again'))}</button>`
                : `<button type="button" class="sbs-try-next-date">${this._esc(__('Go to next available'))}</button>`;
            return `
                <div class="sbs-empty-state sbs-availability-empty">
                    <div class="sbs-empty-illustration" aria-hidden="true">
                        <svg width="64" height="64" viewBox="0 0 64 64" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <rect x="8" y="12" width="48" height="44" rx="6" fill="#f3f4f6" stroke="#e5e7eb" stroke-width="2"/>
                            <rect x="8" y="12" width="48" height="12" rx="6" fill="#e5e7eb"/>
                            <rect x="18" y="32" width="8" height="8" rx="2" fill="#d1d5db"/>
                            <rect x="30" y="32" width="8" height="8" rx="2" fill="#d1d5db"/>
                            <rect x="42" y="32" width="8" height="8" rx="2" fill="#d1d5db"/>
                            <rect x="18" y="44" width="8" height="8" rx="2" fill="#d1d5db"/>
                            <rect x="30" y="44" width="8" height="8" rx="2" fill="#d1d5db"/>
                            <circle cx="50" cy="50" r="10" fill="#fef3c7" stroke="#fcd34d" stroke-width="2"/>
                            <text x="50" y="54" text-anchor="middle" font-size="12" font-weight="700" fill="#92400e">!</text>
                        </svg>
                    </div>
                    <span class="sbs-availability-label">${this._esc(label)}</span>
                    <p class="sbs-empty-title">${this._esc(headline)}</p>
                    <p class="sbs-empty-subtext">${this._esc(subtext)}</p>
                    <div class="sbs-empty-actions sbs-availability-actions">
                        ${primaryAction}
                        ${waitlistBtn}
                        ${chooseStaffBtn}
                        ${textUsBtn}
                    </div>
                    ${canJoinWaitlist ? `<p class="sbs-waitlist-recovery-note">${this._esc(__('Join the waitlist and we will email you a booking link if a matching time opens up.'))}</p>` : ''}
                </div>`;
        },
});
})(window, jQuery);
