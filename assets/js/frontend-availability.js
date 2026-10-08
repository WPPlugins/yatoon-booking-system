(function(window,$){'use strict';const __=window.wp&&window.wp.i18n&&window.wp.i18n.__?text=>window.wp.i18n.__(text,'yatoon-booking-system'):text=>text;const _x=window.wp&&window.wp.i18n&&window.wp.i18n._x?(text,context)=>window.wp.i18n._x(text,context,'yatoon-booking-system'):text=>text;const BookingForm=window.YatoonSquareBookingForm;if(!BookingForm||!$)return;class YatoonAvailabilityMethods{_loadAvailableTimesNow(date, backgroundLookup) {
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
                timeout: 15000,
                data: {
                    action:          'yatoon_get_available_times',
                    nonce:           yatoonData.nonce,
                    service_id:      activeSvc.id,
                    staff_id:        activeStaff ? activeStaff.id : 0,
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
                            service_id: row.service.id, staff_id: Number(row.staff && row.staff.id) || 0,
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
                                    label:            staffId !== 0 ? self.getFirstName(ps.staff.name) : __('Any available professional')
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
                                label:            staffId !== 0 ? self.getFirstName(self.selectedStaff.name) : __('Any available professional')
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
        }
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
                dateLabel = dateObj.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' });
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
        }
_availabilityLevel(count) {
            if (count === null || typeof count === 'undefined') return 'checking';
            if (count <= 0) return 'none';
            if (count < 4) return 'low';
            if (count < 8) return 'medium';
            return 'high';
        }
_dayFullnessClasses(count) {
            if (count === null || typeof count === 'undefined') return [];
            if (count <= 0) return ['sbs-day-full'];
            if (count < 4)  return ['sbs-day-busy'];
            return [];
        }
_dateButtonAriaLabel(dateStr, count) {
            const parts = String(dateStr || '').split('-').map(Number);
            let dateLabel = String(dateStr || '');
            if (parts.length === 3 && !parts.some(isNaN)) {
                const d = new Date(parts[0], parts[1] - 1, parts[2]);
                dateLabel = d.toLocaleDateString(undefined, { year: 'numeric', month: 'long', day: 'numeric' });
            }
            if (count === null || typeof count === 'undefined') {
                return dateLabel;
            }
            const availability = count > 0
                // Translators: %d is the number of bookable time slots left.
                ? __('%d time slots available').replace('%d', count)
                : __('Fully booked');
            return `${dateLabel}, ${availability}`;
        }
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
        }
_densityServiceIds() {
            const ids = [];
            const push = (id) => {
                const n = parseInt(id, 10);
                if (n > 0 && ids.indexOf(n) === -1) ids.push(n);
            };
            (this.pendingServices || []).forEach((ps) => { if (ps && ps.service) push(ps.service.id); });
            if (this.selectedService) push(this.selectedService.id);
            return ids.slice(0, 5);
        }
_densityStaffId() {
            const pending = this.pendingServices || [];
            if (pending.length > 0) {
                const ids = pending
                    .map((ps) => (ps && ps.staff ? parseInt(ps.staff.id, 10) || 0 : 0))
                    .filter((id) => id > 0);
                return (ids.length === pending.length && new Set(ids).size === 1) ? ids[0] : 0;
            }
            return this.selectedStaff ? (parseInt(this.selectedStaff.id, 10) || 0) : 0;
        }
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
        }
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

            // Three concurrent lookups keep a week quick while protecting the
            // provider and the public 60-requests/minute availability limit.
            for (let i = 0; i < Math.min(3, queue.length); i++) worker();
        }
loadAvailabilityDensity(force) {
            const self = this;
            if (typeof yatoonData === 'undefined' || !yatoonData || !yatoonData.ajax_url) return;

            const serviceIds = self._densityServiceIds();
            if (!serviceIds.length) return;      // nothing chosen yet - nothing to ask about
            const range = self._visibleDateRange();
            if (!range) return;

            const staffId    = self._densityStaffId();
            const locationId = parseInt(yatoonData.locationId, 10) || 0;
            const key = [range.start, range.end, staffId, locationId, serviceIds.join(',')].join('|');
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
        }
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
        }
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
        }
_isTodayDate(dateStr) {
            if (!dateStr) return false;
            const now = ysSiteNow();
            const today = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
            return String(dateStr) === today;
        }
_filterPastSlotsForDate(times, dateStr) {
            if (!Array.isArray(times) || !times.length) return [];
            if (!this._isTodayDate(dateStr)) return times;
            const nowMs = Date.now();
            return times.filter(function(time) {
                if (!time || !time.start_at) return true;
                const slotMs = new Date(time.start_at).getTime();
                return isNaN(slotMs) || slotMs > nowMs;
            });
        }
_dateLabel(dateStr) {
            if (!dateStr) return 'this date';
            const parts = String(dateStr).split('-').map(Number);
            if (parts.length !== 3 || parts.some(isNaN)) return 'this date';
            const d = new Date(parts[0], parts[1] - 1, parts[2]);
            if (this._isTodayDate(dateStr)) return 'today';
            return d.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' });
        }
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
                    from_date:      fromDate,
                    option_ids:     optionIds,
                    all_staff_ids:  allStaffIds,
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
        }
_noTimesHtml(msg, dateStr, state) {
            const rawMsg = String(msg || '').trim();
            const lower = rawMsg.toLowerCase();
            const isNetwork = lower.includes('network') || lower.includes('timeout') || lower.includes('request failed');
            const isConnection = state === 'error' || lower.includes('square') || lower.includes('vagaro') || lower.includes('connection') || /\bapi\b/.test(lower);
            const isClosed = lower.includes('closed') || lower.includes('passed') || lower.includes('business hours');
            const staffName = this.selectedStaff && parseInt(this.selectedStaff.id) !== 0 ? this.getFirstName(this.selectedStaff.name) : null;
            const serviceName = this.selectedService && this.selectedService.name ? this.selectedService.name : __('your appointment');
            const pendingCount = this.pendingServices ? this.pendingServices.length : 0;
            const serviceLabel = pendingCount > 1 ? __('your appointment') : serviceName;
            const dateLabel = this._dateLabel(dateStr);

            let label = __('No times found');
            let headline = rawMsg || __('No available times for %s.').replace('%s', dateLabel);
            const legacyHelp = ['Try another date, choose another staff member, or text us and we can help.', 'Try another date, choose another staff member, edit your services, or text us and we can help.'];
            let subtext = yatoonData.availabilityHelp && !legacyHelp.includes(yatoonData.availabilityHelp)
                ? yatoonData.availabilityHelp : __('Try another date or choose a different professional.');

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

            const chooseStaffBtn = staffName
                ? `<button type="button" class="sbs-try-other-staff">${this._esc(__('Choose another professional'))}</button>`
                : `<button type="button" class="sbs-availability-choose-staff">${this._esc(__('Choose a professional'))}</button>`;
            const canJoinWaitlist = yatoonData.waitlistEnabled && !isNetwork && !isConnection && !isClosed;
            const waitlistBtn = canJoinWaitlist
                ? `<button type="button" class="sbs-join-waitlist">${this._esc(__('Join Waitlist'))}</button>`
                : '';
            const textUsBtn = yatoonData.textUsEnabled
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
                    ${canJoinWaitlist ? `<p class="sbs-waitlist-recovery-note">${this._esc(__('If a time opens up, we will email you a link to book it.'))}</p>` : ''}
                </div>`;
        }
initWeekView() {
            const self = this;
            // Expose on instance so external code (e.g. _findAndGoNextAvailable) can jump weeks
            self._weekStart = ysSiteNow();
            self._weekStart.setHours(0, 0, 0, 0);
            // Keep local alias for the closure below
            const getWeekStart = () => self._weekStart;

            // -- Month View --------------------------------------------------
            self._monthDate = ysSiteNow();
            self._monthDate.setDate(1);
            self._monthDate.setHours(0, 0, 0, 0);

            function renderMonthView() {
                const today = ysSiteNow(); today.setHours(0,0,0,0);
                const maxAdvanceDays = Math.max(1, Math.min(730, parseInt((yatoonData && yatoonData.maxAdvanceDays) || 90, 10) || 90));
                const maxDate = ysSiteNow(); maxDate.setDate(maxDate.getDate() + maxAdvanceDays);
                const year  = self._monthDate.getFullYear();
                const month = self._monthDate.getMonth();
                const monthNames = [__('January'),__('February'),__('March'),__('April'),__('May'),__('June'),
                                    __('July'),__('August'),__('September'),__('October'),__('November'),__('December')];
                const dayNames = [_x('Sun','weekday abbreviation'),_x('Mon','weekday abbreviation'),_x('Tue','weekday abbreviation'),_x('Wed','weekday abbreviation'),_x('Thu','weekday abbreviation'),_x('Fri','weekday abbreviation'),_x('Sat','weekday abbreviation')];
                const firstDay = new Date(year, month, 1).getDay();
                const daysInMonth = new Date(year, month + 1, 0).getDate();

                let html = `<div class="sbs-month-header">
                    <button type="button" class="sbs-month-prev">&lt;</button>
                    <span class="sbs-month-title">${monthNames[month]} ${year}</span>
                    <button type="button" class="sbs-month-next">&gt;</button>
                </div>
                <div class="sbs-month-grid">`;

                // Day name headers
                dayNames.forEach(d => {
                    html += `<div class="sbs-month-dayname">${d}</div>`;
                });

                // Empty cells before first day
                for (let i = 0; i < firstDay; i++) {
                    html += `<div class="sbs-month-cell empty"></div>`;
                }

                // Day cells
                for (let d = 1; d <= daysInMonth; d++) {
                    const date   = new Date(year, month, d);
                    const isPast = date < today;
                    const isFuture = date > maxDate;
                    const isToday = date.getTime() === today.getTime();
                    const y = date.getFullYear();
                    const m = String(date.getMonth() + 1).padStart(2,'0');
                    const ds = String(d).padStart(2,'0');
                    const dateStr = `${y}-${m}-${ds}`;
                    const disabled = isPast || isFuture;
                    const availability = self._dateAvailability[dateStr];
                    const availabilityClass = typeof availability !== 'undefined'
                        ? 'sbs-availability-' + self._availabilityLevel(availability)
                        : '';
                    // 4.6.2: fullness classes and a real accessible name, both
                    // driven by the batch-fetched density. Rendering them here as
                    // well as in _applyDensityToCalendar means a view rebuilt
                    // after the fetch (month paging, week paging) comes up already
                    // correct instead of flashing blank until the next repaint.
                    const fullnessClass = self._dayFullnessClasses(availability).join(' ');
                    const ariaLabel = self._dateButtonAriaLabel(
                        dateStr,
                        typeof availability === 'undefined' ? null : availability
                    );
                    const classes = ['sbs-month-cell sbs-day-button',
                        disabled ? 'disabled' : '',
                        availabilityClass,
                        fullnessClass,
                        isToday  ? 'today' : ''].filter(Boolean).join(' ');
                    html += `<button type="button" class="${classes}" data-date="${dateStr}" aria-label="${self._esc(ariaLabel)}" aria-pressed="false" ${typeof availability === 'undefined' ? '' : `data-availability-count="${availability}"`} ${disabled ? 'disabled' : ''}>
                        <span class="sbs-month-day-number" aria-hidden="true">${d}</span>
                        <span class="sbs-date-availability-meter" aria-hidden="true"><span></span></span>
                    </button>`;
                }

                html += `</div>`;
                $('.sbs-month-view').html(html);
            }

            // 4.6.2: every control that changes which dates are on screen now
            // asks for that range's density. loadAvailabilityDensity() keys on
            // the range + staff + services, so paging back to a month already
            // fetched costs nothing.
            $(document).on('click', '.sbs-month-prev', function() {
                self._monthDate.setMonth(self._monthDate.getMonth() - 1);
                renderMonthView();
                self.loadAvailabilityDensity();
            });
            $(document).on('click', '.sbs-month-next', function() {
                self._monthDate.setMonth(self._monthDate.getMonth() + 1);
                renderMonthView();
                self.loadAvailabilityDensity();
            });
            // ----------------------------------------------------------------

            function renderWeekView() {
                const currentWeekStart = self._weekStart;
                const weekStart = new Date(currentWeekStart);
                const weekEnd   = new Date(currentWeekStart);
                weekEnd.setDate(weekEnd.getDate() + 6);
                const rangeOpts = { month:'short', day:'numeric' };
                $('.sbs-week-range').text(
                    weekStart.toLocaleDateString(undefined, rangeOpts) + ' - ' +
                    weekEnd.toLocaleDateString(undefined, rangeOpts)
                );
                const today    = ysSiteNow(); today.setHours(0,0,0,0);
                const dayNames = [_x('Sun','weekday abbreviation'),_x('Mon','weekday abbreviation'),_x('Tue','weekday abbreviation'),_x('Wed','weekday abbreviation'),_x('Thu','weekday abbreviation'),_x('Fri','weekday abbreviation'),_x('Sat','weekday abbreviation')];
                let html = '';
                for (let i = 0; i < 7; i++) {
                    const date   = new Date(weekStart);
                    date.setDate(date.getDate() + i);
                    const isPast  = date < today;
                    const isToday = date.getTime() === today.getTime();
                    const y = date.getFullYear();
                    const m = String(date.getMonth() + 1).padStart(2,'0');
                    const d = String(date.getDate()).padStart(2,'0');
                    const dateStr = `${y}-${m}-${d}`;
                    const availability = self._dateAvailability[dateStr];
                    const availabilityClass = typeof availability !== 'undefined'
                        ? 'sbs-availability-' + self._availabilityLevel(availability)
                        : '';
                    // 4.6.2: see the month view above - same fullness classes and
                    // same accessible name. The three visible spans are marked
                    // aria-hidden so the button reads as one label ("September 5,
                    // 2026, 3 time slots available") instead of "Sep Mon 5".
                    const fullnessClass = self._dayFullnessClasses(availability).join(' ');
                    const ariaLabel = self._dateButtonAriaLabel(
                        dateStr,
                        typeof availability === 'undefined' ? null : availability
                    );
                    const classes = ['sbs-day-button', isPast ? 'disabled' : '', availabilityClass, fullnessClass, isToday ? 'today' : ''].filter(Boolean).join(' ');
                    html += `<button type="button" class="${classes}" data-date="${dateStr}" aria-label="${self._esc(ariaLabel)}" aria-pressed="false" ${typeof availability === 'undefined' ? '' : `data-availability-count="${availability}"`} ${isPast ? 'disabled' : ''}>
                        <span class="sbs-day-month" aria-hidden="true">${date.toLocaleDateString(undefined, { month: 'short' })}</span>
                        <span class="sbs-day-name" aria-hidden="true">${dayNames[date.getDay()]}</span>
                        <span class="sbs-day-number" aria-hidden="true">${date.getDate()}</span>
                        <span class="sbs-date-availability-meter" aria-hidden="true"><span></span></span>
                    </button>`;
                }
                $('.sbs-week-days').html(html);
            }
            
            $(document).on('click', '.sbs-view-toggle', function() {
                const view = $(this).data('view');
                $('.sbs-view-toggle').removeClass('active').attr('aria-pressed', 'false');
                $(this).addClass('active').attr('aria-pressed', 'true');
                if (view === 'week') {
                    $('.sbs-week-view').addClass('active');
                    $('.sbs-month-view').removeClass('active');
                    renderWeekView();
                } else {
                    $('.sbs-week-view').removeClass('active');
                    $('.sbs-month-view').addClass('active');
                    renderMonthView();
                }
                // 4.6.2: week and month cover different ranges, so switching view
                // is a range change like any other.
                self.loadAvailabilityDensity();
            });
            $(document).on('click', '.sbs-week-prev', function() {
                self._weekStart.setDate(self._weekStart.getDate() - 7);
                renderWeekView();
                self.loadAvailabilityDensity();
            });
            $(document).on('click', '.sbs-week-next', function() {
                self._weekStart.setDate(self._weekStart.getDate() + 7);
                renderWeekView();
                self.loadAvailabilityDensity();
            });
            $(document).on('click', '.sbs-day-button', function() {
                if ($(this).hasClass('disabled')) return;
                $('.sbs-day-button').removeClass('selected').attr('aria-pressed', 'false');
                $(this).addClass('selected').attr('aria-pressed', 'true');
                const selectedDate = $(this).data('date');
                // 4.6.2: immediate, not debounced. Tapping a day is the single
                // most deliberate action on this step and the customer is looking
                // straight at the slot list; a 250ms hold would read as lag.
                // Rapid taps are already de-duplicated by the sequence number and
                // abort() inside _loadAvailableTimesNow().
                self.loadAvailableTimes(selectedDate, true);
            });
            // Expose render functions so external code can refresh views
            self._renderWeekView  = renderWeekView;
            self._renderMonthView = renderMonthView;
            renderWeekView();
        }
getNextDayName() {
            const tomorrow = ysSiteNow();
            tomorrow.setDate(tomorrow.getDate() + 1);
            return tomorrow.toLocaleDateString(undefined, { weekday:'long', month:'long', day:'numeric' });
        }}Object.getOwnPropertyNames(YatoonAvailabilityMethods.prototype).forEach(function(name){if(name!=='constructor')Object.defineProperty(BookingForm.prototype,name,Object.getOwnPropertyDescriptor(YatoonAvailabilityMethods.prototype,name));});})(window,window.jQuery);
