/* Yatoon booking form: summary, cart, mobile cart and week calendar. Loaded after frontend.js. */
(function (window, $) {
'use strict';
const __ = window.wp && window.wp.i18n && typeof window.wp.i18n.__ === 'function' ? function (s) { return window.wp.i18n.__(s, 'yatoon-booking-system'); } : function (s) { return s; };
const _x = window.wp && window.wp.i18n && typeof window.wp.i18n._x === 'function' ? function (s, c) { return window.wp.i18n._x(s, c, 'yatoon-booking-system'); } : function (s) { return s; };
const { ysSiteNow, ysSiteOffsetMin, ysFormatMoney, ysPriceVaries, ysMoneyFrom, ysCalcDeposit, validateBookingPhone, validateUSPhone, showFieldError, showPhoneError, validateCustomerName, validateCustomerEmail, ysFocusTrap } = window.YatoonBookingHelpers;
window.YatoonDefineMethods(window.YatoonSquareBookingForm, {


        _calcDurationPrice() {
            const hasMain = (this.selectedOptions || []).some(o => !o.is_addon);
            return {
                duration: this._serviceDuration({ service: this.selectedService, options: this.selectedOptions, staff: this.selectedStaff }),
                price: this._optionsPrice(this.selectedService, this.selectedOptions),
                hasExact: !!this.selectedService && (!this._optionHasMainGroup || hasMain)
            };
        },

        // FIX: Summary now shows category + service name, with X remove buttons
        updateSummary() {
            this._updateStepAccordion();
            const hasPending  = this.pendingServices.length > 0;
            const hasService  = hasPending || !!this.selectedService;
            const $summaryBox = $('.sbs-booking-summary');
            const self        = this;
            // -- Confirmed cart items section (shown at top during steps 1-4) --
            let cartSectionHtml = '';
            if (this.bookingCart.length > 0) {
                let cartRows = '';
                this.bookingCart.forEach(function(item, idx) {
                    const title    = __('Appointment') + ' ' + (idx + 1);
                    const services = item.services || [{ service: item.service, options: item.options, staff: item.staff }];
                    const svcSummary = services.map(function(s) {
                        const label     = self._svcDisplayLabelHtml(s.service, s.options);
                        const staffName = s.staff ? self.getFirstName(s.staff.name) : '-';
                        return '<div style="font-size:12px;color:var(--yatoon-scheme-text,#374151);"><strong>' + label + '</strong><br><span style="color:var(--yatoon-scheme-muted,#6b7280);">' + self._esc(staffName) + '</span></div>';
                    }).join('');
                    const parts = item.dateTime.date.split('-');
                    const dObj  = new Date(parts[0], parts[1]-1, parts[2]);
                    const dStr  = dObj.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, { month:'short', day:'numeric' });
                    cartRows += '<div class="sbs-checkout-appt-card" style="border:1px solid #e5e7eb;border-radius:8px;padding:10px 12px;margin-bottom:8px;background:#fff;">'
                        + '<div class="sbs-checkout-appt-head" style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">'
                        + '<span class="sbs-checkout-appt-title" style="font-size:12px;font-weight:700;color:var(--yatoon-scheme-text,#111);">' + title + '</span>'
                        + '<div class="sbs-checkout-actions" style="display:flex;gap:4px;">'
                        + '<button type="button" class="sbs-sidebar-cart-edit" data-index="' + idx + '" style="background:#e0e7ff;color:#4338ca;border:none;padding:2px 8px;border-radius:4px;cursor:pointer;font-size:11px;font-weight:600;">' + self._esc(__('Edit')) + '</button>'
                        + '<button type="button" class="sbs-sidebar-cart-remove" data-index="' + idx + '" style="background:#fee2e2;color:#dc2626;border:none;padding:2px 8px;border-radius:4px;cursor:pointer;font-size:11px;font-weight:600;">' + self._esc(__('Remove')) + '</button>'
                        + '</div></div>'
                        + svcSummary
                        + '<div class="sbs-checkout-time" style="font-size:11px;color:#9ca3af;margin-top:4px;">' + dStr + ' ' + self._esc(__('at')) + ' ' + self._esc(item.dateTime.display) + '</div>'
                        + '</div>';
                });
                const MAX_APPTS  = 2;
                const canAddMore = this.bookingCart.length < MAX_APPTS;
                // On review, show selected appointments without an in-progress header.
                const isStep5 = this.currentStep === 5;
                cartSectionHtml  = '<div style="margin-bottom:12px;">'
                    + '<div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#9ca3af;font-weight:600;margin-bottom:8px;">' + self._esc(__('Selected appointments (%s)').replace('%s', this.bookingCart.length + '/' + MAX_APPTS)) + '</div>'
                    + cartRows
                    + (!isStep5 && canAddMore ? '<div style="border-top:1px solid #f3f4f6;margin:10px 0;"></div>'
                        + '<div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#9ca3af;font-weight:600;margin-bottom:8px;">' + __('Appointment') + ' ' + (this.bookingCart.length + 1) + ' - ' + __('In Progress') + '</div>'
                        : (!isStep5 ? '<div style="font-size:12px;color:#dc2626;text-align:center;padding:6px;background:#fee2e2;border-radius:6px;">' + self._esc(__('Maximum 2 appointments reached')) + '</div>' : ''))
                    + '</div>';
            }

            if (hasPending) {
                // Multi-service mode
                let rowsHtml = '';
                // Sort for display: group by person (Me first, then guests in first-seen order)
                // Keep original idx so edit/remove buttons still point to correct pendingServices slot
                const pendingWithIdx = this.pendingServices.map(function(s, idx) { return { s: s, idx: idx }; });
                const seenLabels = [];
                pendingWithIdx.forEach(function(item) {
                    const lbl = item.s.guestLabel || 'Me';
                    if (seenLabels.indexOf(lbl) === -1) seenLabels.push(lbl);
                });
                seenLabels.sort(function(a, b) {
                    if (a === 'Me') return -1;
                    if (b === 'Me') return 1;
                    return 0;
                });
                const sortedForDisplay = [];
                seenLabels.forEach(function(lbl) {
                    pendingWithIdx.forEach(function(item) {
                        if ((item.s.guestLabel || 'Me') === lbl) sortedForDisplay.push(item);
                    });
                });
                sortedForDisplay.forEach(function(item) {
                    const s = item.s; const idx = item.idx;
                    const svcLabel   = self._svcDisplayLabelHtml(s.service, s.options);
                    const svcPrice   = self._optionsPrice(s.service, s.options);
                    const svcDur     = self._formatDurationRange(self._serviceDurationRange(s));
                    const gLabel     = s.guestLabel || 'Me';
                    const safeGLabel = self._esc(self._displayGuestLabel(gLabel));
                    const hasPeople  = self.pendingServices.some(function(ps){ return ps.guestLabel && ps.guestLabel !== 'Me'; });
                    const personBadge = (hasPeople || gLabel !== 'Me')
                        ? `<span style="display:inline-block;background:${gLabel === 'Me' ? '#dbeafe' : '#dcfce7'};color:${gLabel === 'Me' ? '#1d4ed8' : '#16a34a'};border-radius:4px;font-size:10px;font-weight:700;padding:1px 6px;margin-right:4px;">${safeGLabel}</span>`
                        : '';
                    const personSep = personBadge ? `<span style="color:#9ca3af;margin-right:4px;">-</span>` : '';
                    const staffSelectHtml = self._buildStaffSelect(s, idx);
                    rowsHtml += `
                        <div class="sbs-summary-item sbs-summary-pending-row" data-pending-idx="${idx}"
                             style="flex-direction:column;align-items:stretch;border-bottom:1px solid #f3f4f6;padding-bottom:10px;margin-bottom:6px;">
                            <div class="sbs-summary-service-content">
                                <div class="sbs-summary-service-name">${personBadge}${personSep}${svcLabel}</div>
                                <div class="sbs-summary-service-professional">${staffSelectHtml}</div>
                                <div class="sbs-summary-service-meta"><span>${svcDur} ${__('min')}</span><span>${ysMoneyFrom(svcPrice, self._priceVaries(s.service, s.options))}</span></div>
                            </div>
                            <div class="sbs-service-actions" role="group" aria-label="${self._esc(__('Service actions'))}">
                                <button type="button" class="sbs-pending-edit-btn" data-idx="${idx}" aria-label="${self._esc(__('Edit this service'))}">${__('Edit')}</button>
                                <button type="button" class="sbs-pending-remove-btn sbs-summary-remove-service-btn" data-idx="${idx}" aria-label="${self._esc(__('Remove this service'))}">${__('Remove')}</button>
                            </div>
                        </div>`;
                });

                const totalDur   = this._formatDurationRange(this._appointmentDurationRange(this.pendingServices));
                const totalPrice = this.pendingServices.reduce(function(sum,s){ return sum + self._optionsPrice(s.service, s.options); }, 0);

                let dtRow = '';
                if (this.selectedDateTime) {
                    const dtParts = this.selectedDateTime.date.split('-');
                    const dtObj   = new Date(dtParts[0], dtParts[1]-1, dtParts[2]);
                    const dtStr   = dtObj.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, { weekday:'long', month:'long', day:'numeric' });
                    dtRow = `
                        <div class="sbs-summary-item" style="margin-top:4px;">
                            <div style="flex:1;">
                                <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#9ca3af;font-weight:600;margin-bottom:2px;">${__('Date & Time')}</div>
                                <span style="font-size:13px;color:#111;">${dtStr} at ${this._esc(this.selectedDateTime.display)}</span>
                            </div>
                            <div style="display:flex;gap:4px;">
                                <button type="button" class="sbs-summary-edit-btn" data-goto="4"
                                        style="background:#f3f4f6;color:#374151;border:none;border-radius:5px;padding:3px 8px;font-size:11px;font-weight:600;cursor:pointer;">${__('Edit')}</button>
                            </div>
                        </div>`;
                } else {
                    dtRow = `
                        <div class="sbs-summary-item" style="margin-top:4px;">
                            <div style="flex:1;">
                                <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#9ca3af;font-weight:600;margin-bottom:2px;">${__('Date & Time')}</div>
                                <span style="font-size:13px;color:#9ca3af;">${__('Not selected')}</span>
                            </div>
                        </div>`;
                }

                // 4.4.3: this panel rebuild writes its own total, so it needs
                // the tax line too - otherwise it silently overwrites the row
                // added by updateSummary() and shows the pre-tax figure again.
                const taxA = this._taxParts(totalPrice);
                const summaryHtml = `
                    <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#9ca3af;font-weight:600;margin-bottom:10px;">
                        ${this._selectionSummaryLabel()}
                    </div>
                    ${rowsHtml}
                    ${dtRow}
                    ${taxA.row}
                    <div class="sbs-summary-item sbs-summary-total" style="border-top:2px solid var(--sbs-line,#f3f4f6);margin-top:10px;padding-top:12px;">
                        <div>
                            <div style="font-weight:600;font-size:15px;">${__('Total')}</div>
                            <div style="font-size:12px;color:var(--sbs-muted,#6b7280);">${__('Appointment Length: %s min').replace('%s', totalDur)}</div>
                        </div>
                        <span id="sbs-summary-total" style="font-size:18px;font-weight:700;color:var(--primary-color,#ec4899);">${ysMoneyFrom(taxA.total, this._anyPriceVaries())}</span>
                    </div>
                    ${this._variesNoteHtml(this._anyPriceVaries())}
                    ${this._depositRowHtml(taxA.total)}`;

                $summaryBox.html(cartSectionHtml + summaryHtml);
                // Bind inline staff dropdown change
                $summaryBox.off('change.inlineStaff').on('change.inlineStaff', '.sbs-inline-staff-sel', function() {
                    const svcId   = $(this).data('svc-id');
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
                    const idx = parseInt($(this).data('pending-idx'));
                    // Prefer the exact pending-service index so duplicate services can each choose different staff.
                    const ps = (!Number.isNaN(idx) && self.pendingServices[idx])
                        ? self.pendingServices[idx]
                        : self.pendingServices.find(function(s) { return String(s.service.id) === String(svcId); });
                    if (ps) {
                        ps.staff = {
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
                        // 4.6.2: as above - refresh the calendar heat map for the
                        // newly chosen staff member, not just the open day.
                        if (self.currentStep === 4) self.loadAvailabilityDensity(true);
                        // Reload available times for the new staff selection
                        const selDate = $('.sbs-day-button.selected').data('date');
                        if (selDate && self.currentStep === 4) {
                            self.loadAvailableTimes(selDate);
                        }
                    }
                });
                $summaryBox.off('click.pending').on('click.pending', '.sbs-pending-edit-btn', function() {
                    self._editPendingService(parseInt($(this).data('idx')));
                }).on('click.pending', '.sbs-pending-remove-btn', function() {
                    self._removePendingService(parseInt($(this).data('idx')));
                });

            } else if (this.currentStep === 5 && this.bookingCart.length > 0) {
                // Step 5 (Review & Book): only show confirmed cart items, no in-progress rows
                $summaryBox.html(cartSectionHtml);
                // updateSummaryForCheckout() will append the total row
            } else {
                // Single service in-progress (steps 1-3)
                const calcResult     = this._calcDurationPrice();
                const duration       = calcResult.duration;
                const price          = calcResult.price;
                const hasExact       = calcResult.hasExact;
                const selectedStaffName = this.selectedStaff ? this._esc(this.getFirstName(this.selectedStaff.name)) : __('Not selected');
                let serviceDisplay   = __('No services added yet');
                if (this.selectedService) {
                    serviceDisplay = this.selectedService.category
                        ? this.selectedService.category + ' - ' + this.selectedService.name
                        : this.selectedService.name;
                }

                let optRow = '';
                const visibleOptions = this._filterOptNames(this.selectedOptions, this.selectedService);
                if (visibleOptions.length > 0) {
                    optRow = `
                        <div class="sbs-summary-item" id="sbs-summary-options-container">
                            <div style="flex:1;">
                                <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#9ca3af;font-weight:600;margin-bottom:2px;">${__('Options')}</div>
                                <span id="sbs-summary-options" style="font-size:14px;">${this._esc(visibleOptions.map(function(o){return o.name;}).join(', '))}</span>
                            </div>
                            <div style="display:flex;gap:4px;align-items:center;">
                                <button type="button" class="sbs-summary-edit-btn" data-goto="2"
                                        style="background:#f3f4f6;color:#374151;border:none;border-radius:5px;padding:3px 8px;font-size:11px;font-weight:600;cursor:pointer;">${__('Edit')}</button>
                            </div>
                        </div>`;
                }

                const dtColor  = this.selectedDateTime ? '#111' : '#9ca3af';
                let dtText     = __('Not selected');
                let dtEditBtn  = '';
                if (this.selectedDateTime) {
                    const dtParts2 = this.selectedDateTime.date.split('-');
                    const dtObj2   = new Date(dtParts2[0], dtParts2[1]-1, dtParts2[2]);
                    dtText    = dtObj2.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, { weekday:'long', month:'long', day:'numeric' }) + ' at ' + this.selectedDateTime.display;
                    dtEditBtn = `
                        <div style="display:flex;gap:4px;align-items:center;">
                            <button type="button" class="sbs-summary-edit-btn" data-goto="4"
                                    style="background:#f3f4f6;color:#374151;border:none;border-radius:5px;padding:3px 8px;font-size:11px;font-weight:600;cursor:pointer;">${__('Edit')}</button>
                        </div>`;
                }

                $summaryBox.html(cartSectionHtml + `
                    <div class="sbs-summary-item${hasService ? '' : ' sbs-empty-booking-state'}" id="sbs-summary-row-service">
                        <div style="flex:1;">
                            <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#9ca3af;font-weight:600;margin-bottom:2px;">${__('Service')}</div>
                            <span id="sbs-summary-service" style="color:${hasService ? '#1a1a1a' : '#9ca3af'};font-size:14px;">${this._esc(serviceDisplay)}</span>
                        </div>
                        ${hasService ? `
                        <div style="display:flex;gap:4px;align-items:center;">
                            <button type="button" class="sbs-summary-edit-btn" data-goto="1"
                                    style="background:#f3f4f6;color:#374151;border:none;border-radius:5px;padding:3px 8px;font-size:11px;font-weight:600;cursor:pointer;">${__('Edit')}</button>
                            <button type="button" class="sbs-summary-remove-btn sbs-summary-remove-service-btn" data-remove="service"
                                    aria-label="${__('Remove selected service')}" title="${__('Remove service')}">${__('Remove')}</button>
                        </div>` : ''}
                    </div>
                    ${optRow}
                    <div class="sbs-summary-item" id="sbs-summary-row-staff">
                        <div style="flex:1;">
                            <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#9ca3af;font-weight:600;margin-bottom:2px;">${this._staffTitleCase()}</div>
                            <span id="sbs-summary-staff" style="color:${this.selectedStaff ? '#1a1a1a' : '#9ca3af'};font-size:14px;">${selectedStaffName}</span>
                        </div>
                        ${this.selectedStaff ? `
                        <div style="display:flex;gap:4px;align-items:center;">
                            <button type="button" class="sbs-summary-edit-btn" data-goto="3"
                                    style="background:#f3f4f6;color:#374151;border:none;border-radius:5px;padding:3px 8px;font-size:11px;font-weight:600;cursor:pointer;">${__('Edit')}</button>
                        </div>` : ''}
                    </div>
                    <div class="sbs-summary-item" id="sbs-summary-row-datetime">
                        <div style="flex:1;">
                            <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#9ca3af;font-weight:600;margin-bottom:2px;">${__('Date & Time')}</div>
                            <span id="sbs-summary-datetime" style="color:${dtColor};font-size:14px;">${this._esc(dtText)}</span>
                        </div>
                        ${dtEditBtn}
                    </div>
                    <div class="sbs-summary-item">
                        <div style="flex:1;">
                            <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#9ca3af;font-weight:600;margin-bottom:2px;">${__('Appointment Length')}</div>
                            <span id="sbs-summary-duration" style="font-size:14px;">${hasExact && duration ? duration + ' ' + __('minutes') : '-'}</span>
                        </div>
                    </div>
                    ${hasExact ? this._taxParts(price).row : ''}
                    <div class="sbs-summary-item sbs-summary-total" style="border-top:2px solid var(--sbs-line,#f3f4f6);margin-top:4px;padding-top:14px;">
                        <strong style="font-size:15px;">${__('Total')}</strong>
                        <span id="sbs-summary-total" style="font-size:18px;font-weight:700;color:var(--primary-color,#ec4899);">${hasExact ? ysMoneyFrom(this._taxParts(price).total, this._anyPriceVaries()) : '-'}</span>
                    </div>
                    ${hasExact ? this._variesNoteHtml(this._anyPriceVaries()) : ''}
                    ${hasExact ? this._depositRowHtml(this._taxParts(price).total) : ''}`);
            }

            this._renderDrawer();
            this._updateMobileCartBar();

            // Bind sidebar cart edit/remove buttons
            $summaryBox.off('click.sidecart')
                .on('click.sidecart', '.sbs-sidebar-cart-edit', function() {
                    self.editCartItem(parseInt($(this).data('index')));
                })
                .on('click.sidecart', '.sbs-sidebar-cart-remove', function() {
                    const removeIndex = parseInt($(this).data('index'));
                    const $overlay = $('<div role="dialog" aria-modal="true" aria-labelledby="sbs-remove-title" aria-describedby="sbs-remove-description" style="position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:9999;display:flex;align-items:center;justify-content:center;padding:20px;">'
                        + '<div style="background:#fff;border-radius:16px;padding:28px 24px;max-width:340px;width:100%;text-align:center;box-shadow:0 20px 60px rgba(0,0,0,0.3);">'
                        + '<div style="font-size:36px;margin-bottom:12px;">!</div>'
                        + '<h3 id="sbs-remove-title" style="margin:0 0 8px;font-size:18px;font-weight:700;color:#111;">' + self._esc(__('Remove appointment %s?').replace('%s', String(removeIndex + 1))) + '</h3>'
                        + '<p id="sbs-remove-description" style="color:#6b7280;font-size:14px;margin:0 0 20px;line-height:1.5;">' + self._esc(__('This will remove all services in this appointment. You cannot undo this action.')) + '</p>'
                        + '<div style="display:flex;gap:10px;">'
                        + '<button type="button" id="sbs-remove-cancel" style="flex:1;background:#f3f4f6;color:#374151;border:none;border-radius:8px;padding:12px;font-size:14px;font-weight:600;cursor:pointer;">' + self._esc(__('Keep it')) + '</button>'
                        + '<button type="button" id="sbs-remove-confirm" style="flex:1;background:#dc2626;color:#fff;border:none;border-radius:8px;padding:12px;font-size:14px;font-weight:600;cursor:pointer;">' + self._esc(__('Yes, Remove')) + '</button>'
                        + '</div></div></div>');
                    $('body').append($overlay);
                    let release = function() {};
                    const close = function() { $overlay.remove(); release(); };
                    release = ysFocusTrap($overlay, close);
                    $overlay.on('click', '#sbs-remove-cancel', close);
                    $overlay.on('click', '#sbs-remove-confirm', function() {
                        close();
                        self.removeFromCart(removeIndex);
                    });
                });
        },


        // Edit a specific pending service - restore it to selectedService and go back to its options step
        _editPendingService(idx) {
            const s = this.pendingServices[idx];
            if (!s) return;
            this.pendingServices.splice(idx, 1);
            this.selectedService  = { ...s.service };
            this.selectedCategory = s.service.category || null;
            this.selectedOptions  = [...s.options];
            this.selectedStaff    = null;
            this.selectedDateTime = null;
            this.updateSummary();
            this.goToStep(2);
            this.loadServiceOptions();
        },

        // Remove a specific pending service with confirmation
        _removePendingService(idx, onRemoved) {
            const self = this;
            const $overlay = $(`
                <div id="sbs-confirm-overlay" role="dialog" aria-modal="true" aria-labelledby="sbs-confirm-title" aria-describedby="sbs-confirm-description" style="position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:99999;display:flex;align-items:center;justify-content:center;padding:16px;">
                  <div style="background:#fff;border-radius:12px;padding:28px 24px;max-width:340px;width:100%;text-align:center;box-shadow:0 8px 32px rgba(0,0,0,.2);">
                    <div style="font-size:28px;margin-bottom:12px;">!</div>
                    <h3 id="sbs-confirm-title" style="margin:0 0 8px;font-size:18px;font-weight:700;">${__('Remove this service?')}</h3>
                    <p id="sbs-confirm-description" style="margin:0 0 20px;color:#6b7280;font-size:14px;">${__('You will need to add it again if you change your mind.')}</p>
                    <div style="display:flex;gap:12px;">
                      <button type="button" id="sbs-confirm-cancel" style="flex:1;padding:12px;background:#f3f4f6;color:#374151;border:none;border-radius:8px;cursor:pointer;font-size:14px;font-weight:600;">${__('Keep it')}</button>
                      <button type="button" id="sbs-confirm-delete" style="flex:1;padding:12px;background:#dc2626;color:#fff;border:none;border-radius:8px;cursor:pointer;font-size:14px;font-weight:600;">${__('Yes, remove')}</button>
                    </div>
                  </div>
                </div>`);
            $('body').append($overlay);
            let release = function() {};
            const close = function() { $overlay.remove(); release(); };
            release = ysFocusTrap($overlay, close);
            $overlay.on('click', '#sbs-confirm-cancel', close);
            $overlay.on('click', '#sbs-confirm-delete', function() {
                close();
                self.pendingServices.splice(idx, 1);
                self.selectedDateTime = null;
                $('#sbs-selected-start-at').val('');
                self._saveSession();
                if (typeof onRemoved === 'function') {
                    onRemoved();
                    return;
                }
                if (self.pendingServices.length === 0) {
                    // No services left - clear all state and go back to step 1
                    self.selectedService  = null;
                    self.selectedCategory = null;
                    self.selectedOptions  = [];
                    self.selectedStaff    = null;
                    // Deselect any highlighted service cards in the list
                    $('.sbs-service-item, .sbs-service-card').removeClass('selected');
                    self.updateSummary();
                    self.goToStep(1);
                } else {
                    self.updateSummary();
                    self._showPendingServicesSummary();
                    // If already on the date/time step, refresh available times immediately
                    if (self.currentStep === 4) {
                        // 4.6.2: the basket shrank, so days that were full may now
                        // fit. Refresh the whole visible range, not just the open
                        // day, or the calendar keeps showing sold-out cells that
                        // are no longer sold out.
                        self.loadAvailabilityDensity(true);
                        const selectedDate = $('.sbs-day-button.selected').data('date') || $('#sbs-date-picker').val();
                        if (selectedDate) {
                            self.selectedDateTime = null; // clear old selection since services changed
                            self.loadAvailableTimes(selectedDate);
                        }
                    }
                }
            });
        },
        
        updateSummaryForCheckout() {
            // On Step 5, the sidebar is fully rendered by updateSummary() (dynamic cart HTML).
            // Hide ALL static #sbs-summary-* rows so they don't show stale data.
            $('#sbs-summary-row-service, #sbs-summary-options-container, #sbs-summary-row-staff, #sbs-summary-row-datetime, #sbs-summary-row-duration').hide();
            $('#sbs-summary-row-total').hide();
            $('.sbs-booking-summary').addClass('sbs-checkout-card');

            if (this.bookingCart.length === 0) {
                $('#sbs-sidebar-edit-cart').hide();
                $('#sbs-checkout-card-heading').remove();
                return;
            }

            // Remove any previously injected heading (no longer needed - PHP provides it)
            $('#sbs-checkout-card-heading').remove();

            // Show combined total from all cart items
            let totalPrice = 0;
            let totalDuration = 0;
            this.bookingCart.forEach(item => {
                totalPrice    += this.getItemPrice(item);
                totalDuration += this._getItemVisitDuration(item);
            });

            // Inject a step-5-only total row after the cart HTML (or update if exists)
            // 4.4.3: the page renders TWO .sbs-booking-summary containers (a
            // desktop sidebar and a mobile panel; only one is visible at a
            // time). jQuery's .append() with a single element CLONES it into
            // every match, so this produced two elements sharing the id
            // #sbs-step5-total -- and the copy that ended up visible was the
            // one left un-populated, so the customer saw no total at all.
            // Bind to the visible container, and clear any stale copies.
            $('#sbs-step5-total').remove();

            const $summaryHosts = $('.sbs-booking-summary');
            const $host = $summaryHosts.filter(':visible').first().length
                ? $summaryHosts.filter(':visible').first()
                : $summaryHosts.first();

            const $step5Total = $('<div id="sbs-step5-total" class="sbs-checkout-totals"></div>');
            $host.append($step5Total);
            // 4.4.3: the LAST screen before "Confirm Booking" must show what
            // will actually be charged. This row previously printed the pre-tax
            // figure, so on a tax-exclusive shop the final number the customer
            // saw was not the number they were billed.
            const taxC = this._taxParts(totalPrice);
            const checkoutTip = Math.max(0, parseFloat($('#sbs-tip-amount').val()) || 0);
            const taxRows = taxC.hasTax
                ? '<div class="sbs-checkout-total-adjustment">' + taxC.row.replace(/^<div[^>]*>/, '').replace(/<\/div>$/, '') + '</div>'
                    + (checkoutTip > 0 ? '<div class="sbs-checkout-total-adjustment sbs-step5-tip-row"><span>' + __('Tip') + '</span><span>' + ysFormatMoney(checkoutTip) + '</span></div>' : '')
                : '';
            $step5Total.html(
                taxRows
                + '<div class="sbs-checkout-total-primary"><strong>' + __('Total') + '</strong><span class="sbs-checkout-total-amount">' + ysMoneyFrom(taxC.total + checkoutTip, this._anyPriceVaries()) + '</span></div>'
                + '<div class="sbs-checkout-total-duration"><span>' + __('Appointment Length') + '</span><strong>' + this._formatDurationRange(this._cartDurationRange()) + ' ' + __('min') + '</strong></div>'
                + '<div class="sbs-checkout-total-note" hidden></div>'
                + this._variesNoteHtml(this._anyPriceVaries())
            ).show();

            this._refreshServerPriceQuote($step5Total, totalDuration, checkoutTip);

            $('#sbs-sidebar-edit-cart').show();
        },

        _refreshServerPriceQuote($totalRow, totalDuration, checkoutTip) {
            if (!(typeof yatoonData !== 'undefined' && yatoonData.dynamicPricingEnabled) || !this.bookingCart.length) return;
            const services = [];
            this.bookingCart.forEach(item => {
                const rows = item.services || [{ service: item.service, options: item.options || [], staff: item.staff }];
                const guestOffsets = {};
                const itemStartMs = item.dateTime && item.dateTime.start_at
                    ? new Date(item.dateTime.start_at).getTime()
                    : NaN;
                rows.forEach(row => {
                    const guestLabel = row.guestLabel || item.guestLabel || 'Me';
                    const offset = guestOffsets[guestLabel] || 0;
                    services.push({
                        service_id: row.service ? row.service.id : 0,
                        staff_id: row.staff ? row.staff.id : 0,
                        gender_preference: this._genderPreferenceFor(row),
                        option_ids: (row.options || []).map(option => option.id),
                        guest_label: guestLabel,
                        start_at: Number.isFinite(itemStartMs) ? new Date(itemStartMs + offset * 60000).toISOString() : ''
                    });
                    guestOffsets[guestLabel] = offset + this._serviceDuration(row);
                });
            });
            const requestKey = JSON.stringify(services)
                + '|' + ($('#sbs-customer-email').val() || '')
                + '|' + ($('#sbs-customer-phone').val() || '')
                + '|' + ($('#sbs-coupon-code').val() || '')
                + '|' + (yatoonData.locationId || 0)
                + '|' + (document.getElementById('sbs-otp-section')?.dataset.verifiedKey || '');
            if (this._dynamicQuoteKey === requestKey && typeof this._dynamicQuoteSubtotal === 'number') {
                this._renderServerPriceQuote($totalRow, this._dynamicQuoteSubtotal, totalDuration, checkoutTip);
                return;
            }
            this._dynamicQuoteKey = requestKey;
            $.post(yatoonData.ajax_url || yatoonData.ajaxUrl, {
                action: 'yatoon_dynamic_pricing_quote',
                nonce: yatoonData.nonce,
                services_json: JSON.stringify(services),
                start_at: services[0] ? services[0].start_at : '',
                yatoon_location_id: yatoonData.locationId || 0,
                customer_email: $('#sbs-customer-email').val() || '',
                customer_phone: $('#sbs-customer-phone').val() || '',
                otp_channel: yatoonData.verifySmsOtp === '1' ? 'sms' : 'email',
                otp_verified_key: document.getElementById('sbs-otp-section')?.dataset.verifiedKey || '',
                coupon_code: $('#sbs-coupon-code').val() || '',
            }).done(response => {
                if (!response || !response.success || !response.data) return;
                this._dynamicQuoteSubtotal = Math.max(0, parseFloat(response.data.subtotal) || 0);
                this._renderServerPriceQuote($totalRow, this._dynamicQuoteSubtotal, totalDuration, checkoutTip);
            });
        },

        _renderServerPriceQuote($totalRow, subtotal, totalDuration, checkoutTip) {
            if (!$totalRow || !$totalRow.length) return;
            const parts = this._taxParts(subtotal);
            const total = parts.total + checkoutTip;
            $totalRow.find('.sbs-checkout-total-amount').first().text(ysMoneyFrom(total, this._anyPriceVaries()));
            $totalRow.find('.sbs-checkout-total-note').first().text(__('Includes current pricing rules')).prop('hidden', false);
        },

        _renderDrawer() {
            // No-op: drawer content is rendered fresh in _renderMobileCart when opened
        },

        _handleBrowserBack() {
            // Mirrors the Back button logic - called when browser Back is pressed
            const self = this;
            const prevStep = self.currentStep - 1;

            if (self.currentStep === 5 && self.bookingCart.length > 0) {
                const last = self.bookingCart.pop();
                self.pendingServices  = last.services ? [...last.services] : [];
                self.selectedDateTime = null;
                self._saveSession();
                self._showPendingServicesSummary();
                self.goToStep(4);
                return;
            }
            if (self.currentStep === 4) {
                if (self.pendingServices.length > 0) {
                    self._backFromTimeToStaff();
                    return;
                } else if (false && self.bookingCart.length > 0) {
                    self.selectedDateTime = null;
                    self._saveSession();
                    const $slots = $('.sbs-time-slots');
                    $slots.html(self._loadingHtml(__('Loading available times...'), 'times'));
                    const $selectedBtn = $('.sbs-day-button.selected:not(.disabled)');
                    if ($selectedBtn.length) {
                        const date = $selectedBtn.data('date');
                        if (date) self.loadAvailableTimes(date, true);
                    }
                    self._updateMobileCartBar();
                    return;
                } else if (self.bookingCart.length > 0) {
                    const last = self.bookingCart.pop();
                    self.pendingServices  = last.services ? [...last.services] : [];
                    self.selectedDateTime = null;
                    self._saveSession();
                    self._showPendingServicesSummary();
                    const $slots = $('.sbs-time-slots');
                    $slots.html(self._loadingHtml(__('Loading available times...'), 'times'));
                    const $selectedBtn = $('.sbs-day-button.selected:not(.disabled)');
                    if ($selectedBtn.length) {
                        const date = $selectedBtn.data('date');
                        if (date) self.loadAvailableTimes(date, true);
                    }
                    self._updateMobileCartBar();
                    return;
                }
            }
            if (prevStep >= 1) {
                self.goToStep(prevStep);
            }
        },

        _closeDrawer(restoreFocus = false) {
            const $drawer = $('#sbs-mobile-drawer');
            if (restoreFocus || ($drawer[0] && $drawer[0].contains(document.activeElement))) {
                $('#sbs-cart-info').trigger('focus');
            }
            $drawer.removeClass('open').attr('inert', '');
            $('#sbs-cart-info, #sbs-cart-expand-btn').attr('aria-expanded', 'false');
            // After transition ends, set display:none so it doesn't peek on iOS Safari
            setTimeout(function() {
                if (!$drawer.hasClass('open')) $drawer.css('display', 'none');
            }, 320);
            $('#sbs-drawer-backdrop').removeClass('open');
            $('#sbs-cart-expand-btn').removeClass('open');
        },

        initMobileCart() {
            const self = this;
            $('#sbs-mobile-cart-bar').addClass('sbs-separated-actions');
            // Older cached templates placed the icon beside the cart control.
            // Keep the icon and label within the same bounded click target.
            $('#sbs-cart-info').prepend($('#sbs-cart-avatar').attr('aria-hidden', 'true').removeAttr('aria-label'));
            if (!$('#sbs-cart-back-btn').length) {
                $('#sbs-mobile-cart-bar').prepend('<button type="button" id="sbs-cart-back-btn" data-theme-skin="keep" aria-label="' + self._esc(__('Back')) + '">' + self._esc(__('Back')) + '</button>');
            }
            // A native click respects touch cancellation/scroll gestures. Only
            // the explicit cart control opens the drawer, never bar whitespace.
            $(document).on('pointerdown', '#sbs-mobile-cart-bar', function(e) {
                $(this).data('sbsCartPointer', { x: e.clientX, y: e.clientY, time: Date.now() });
            });
            $(document).on('click', '#sbs-cart-info, #sbs-cart-expand-btn', function(e) {
                e.preventDefault();
                // Some touch browsers retarget nearby taps to a control.
                // Keep cart activation inside its visible boundary; keyboard
                // clicks have detail=0 and do not carry pointer coordinates.
                const bounds = this.getBoundingClientRect();
                const origin = $('#sbs-mobile-cart-bar').data('sbsCartPointer');
                $('#sbs-mobile-cart-bar').removeData('sbsCartPointer');
                const point = origin && Date.now() - origin.time < 1500 ? origin : { x: e.clientX, y: e.clientY };
                if (e.detail > 0 && (point.x < bounds.left || point.x > bounds.right || point.y < bounds.top || point.y > bounds.bottom)) return;
                if ($('#sbs-mobile-drawer').hasClass('open')) {
                    self._closeDrawer(true);
                } else {
                    const $drawer = $('#sbs-mobile-drawer');
                    $drawer.removeAttr('inert').css('display', 'block');
                    // Force reflow so transition fires
                    $drawer[0].offsetHeight;
                    $drawer.addClass('open');
                    $('#sbs-drawer-backdrop').addClass('open');
                    $('#sbs-cart-expand-btn').addClass('open');
                    $('#sbs-cart-info, #sbs-cart-expand-btn').attr('aria-expanded', 'true');
                    self._renderMobileCart();
                    $('#sbs-drawer-close-btn').trigger('focus');
                }
            });
            // Compatibility with an older cached template; native buttons
            // already synthesize exactly one click for Enter and Space.
            $(document).on('keydown', '#sbs-cart-info', function(e) {
                if (this.tagName === 'BUTTON') return;
                if (e.key !== 'Enter' && e.key !== ' ') return;
                e.preventDefault();
                $(this).trigger('click');
            });
            $(document).on('keydown', function(e) {
                if (e.key === 'Escape' && $('#sbs-mobile-drawer').hasClass('open')) {
                    e.preventDefault();
                    self._closeDrawer(true);
                }
            });
            $(document).on('click', '#sbs-drawer-close-btn', function() { self._closeDrawer(true); });
            $(document).on('click', '#sbs-drawer-backdrop', function() { self._closeDrawer(true); });
            $(document).on('click', '#sbs-cart-back-btn', function(e) {
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                self._closeDrawer();
                const $back = $('.sbs-form-step.active .sbs-btn-back').first();
                if ($back.length) {
                    $back.trigger('click');
                } else if (self.currentStep > 1) {
                    self.goToStep(self.currentStep - 1, true);
                }
            });
            $(document).on('click', '#sbs-cart-next-btn', function(e) {
                e.preventDefault();
                e.stopPropagation(); // don't open drawer
                if ($(this).prop('disabled')) return;
                if (self._blockWhileDesignUploadInProgress()) return;
                // The rendered label is translatable, so control flow must use
                // the booking state recorded by _updateMobileCartBar().
                const isCheckoutAction = $(this).attr('data-checkout-action') === '1';
                if (isCheckoutAction && self.currentStep === 5) {
                    self._requestCustomerFormSubmit();
                } else if (isCheckoutAction) {
                    self.goToStep(5);
                } else if (self.currentStep === 1 && self.pendingServices.length > 0) {
                    if (self._isGroupAppointmentFlow()) self._showGuestReviewScreen();
                    else self.goToStep(4, true);
                } else if (self.currentStep === 2) {
                    if (!self._validateOptionGroups()) return;
                    self.loadAvailableStaff();
                } else if (self.currentStep === 3) {
                    if (self.selectedService) {
                        self._commitSelectedStaff();
                    } else if (self.pendingServices.length > 0) {
                        self.goToStep(4);
                    }
                } else if (self.currentStep === 4) {
                    self._promptForTime();
                }
            });
            $(document).on('click touchend', '.sbs-mobile-cart-remove', function(e) {
                e.preventDefault();
                e.stopPropagation();
                const lastTouch = $(this).data('sbsLastTouch') || 0;
                if (e.type === 'touchend') {
                    $(this).data('sbsLastTouch', Date.now());
                } else if (Date.now() - lastTouch < 700) {
                    return;
                }
                const index = parseInt($(this).data('index'));
                self._confirmRemove(index, true);
            });
            $(document).on('click', '.sbs-mobile-cart-edit', function() {
                const index = parseInt($(this).data('index'));
                self._closeDrawer();
                self.editCartItem(index);
            });
        },
        
        _inProgressEntry() {
            if (!this.selectedService || this.currentStep > 3) return null;
            return { service: this.selectedService, options: this.selectedOptions || [], staff: this.selectedStaff || null, guestLabel: this._nextGuestLabel || 'Me', _inProgress: true };
        },

        _servicesWithInProgress() {
            const current = this._inProgressEntry();
            return current ? this.pendingServices.concat([current]) : this.pendingServices.slice();
        },

        // Drawer row for the service being chosen now (steps 2-3), so it counts in the cart before it is committed.
        _drawerInProgressRowHtml() {
            const current = this._inProgressEntry();
            if (!current) return '';
            const tr = (text) => (window.wp && window.wp.i18n && typeof window.wp.i18n.__ === 'function' ? window.wp.i18n.__(text, 'yatoon-booking-system') : text);
            const money = window.YatoonBookingHelpers.ysMoneyFrom;
            const duration = this._formatDurationRange(this._serviceDurationRange(current));
            const price = this._optionsPrice(current.service, current.options);
            const staffLabel = current.staff ? this.getFirstName(current.staff.name) : tr('In Progress');
            return `<div class="sbs-drawer-in-progress-row sbs-drawer-detail-row" style="padding:12px 16px;border-bottom:1px solid #f3f4f6;"><div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;"><div style="flex:1;min-width:0;"><div style="font-weight:600;font-size:13px;color:#111;">${this._svcDisplayLabelHtml(current.service, current.options)}</div><div style="font-size:12px;color:#6b7280;">${this._esc(staffLabel)} - ${duration}min</div></div><div style="display:flex;flex-direction:column;align-items:flex-end;gap:4px;flex-shrink:0;"><span style="font-size:13px;font-weight:700;color:#ec4899;">${money(price, this._priceVaries(current.service, current.options))}</span><button type="button" class="sbs-drawer-progress-edit" data-step="2" style="background:#f0fdf4;color:#15803d;border:1px solid #bbf7d0;border-radius:5px;padding:3px 8px;font-size:11px;font-weight:600;cursor:pointer;">${this._esc(tr('Edit'))}</button></div></div></div>`;
        },

        _renderMobileCart() {
            const self = this;
            const container = $('#sbs-mobile-drawer .sbs-booking-summary');

            // -- CASE A: Cart has completed appointments -----------------------
            if (this.bookingCart.length > 0) {
                let html = '<div class="sbs-drawer-appointments" style="padding:16px 16px 8px;">';
                let totalPrice = 0;
                let totalDuration = 0;

                this.bookingCart.forEach((item, index) => {
                    const price    = this.getItemPrice(item);
                    const duration = this._getItemVisitDuration(item);
                    totalPrice    += price;
                    totalDuration += duration;
                    const dateParts = item.dateTime.date.split('-');
                    const dateObj   = new Date(dateParts[0], dateParts[1] - 1, dateParts[2]);
                    const dateStr   = dateObj.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, { month:'short', day:'numeric' });

                    // Multi-service: list all services per cart item
                    const services = item.services || [{ service: item.service, options: item.options, staff: item.staff }];
                    let svcsHtml = '';
                    services.forEach(s => {
                        const svcLabel = this._svcDisplayLabelHtml(s.service, s.options);
                        const staffLabel = s.staff ? this.getFirstName(s.staff.name) : '-';
                        svcsHtml += `
                            <div style="margin-bottom:4px;">
                                <div style="font-weight:600;font-size:14px;color:#111;">${svcLabel}</div>
                                <div style="font-size:12px;color:#6b7280;">${staffLabel}</div>
                            </div>`;
                    });

                    html += `
                        <div class="sbs-drawer-appt-row" style="padding:14px 0;border-bottom:1px solid #f3f4f6;">
                          <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;">
                            <div style="flex:1;min-width:0;">
                                ${svcsHtml}
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;line-height:1.45;">${this._formatItemTimeRange(item, dateStr)}<br><span>${__('Appointment Length: %s min').replace('%s', this._displayItemDuration(item))}</span></div>
                            </div>
                            <div style="display:flex;flex-direction:column;align-items:flex-end;gap:6px;flex-shrink:0;">
                                <span style="font-weight:700;font-size:15px;color:#ec4899;">${ysMoneyFrom(price, this._itemPriceVaries(item))}</span>
                                <div style="display:flex;gap:6px;">
                                    <button type="button" class="sbs-mobile-cart-edit" data-index="${index}"
                                            style="background:#f0f9ff;color:#0369a1;border:1px solid #bae6fd;border-radius:6px;padding:4px 10px;font-size:12px;font-weight:600;cursor:pointer;">${__('Edit')}</button>
                                    <button type="button" class="sbs-mobile-cart-remove" data-index="${index}"
                                            style="background:#fef2f2;color:#dc2626;border:1px solid #fecaca;border-radius:6px;padding:4px 10px;font-size:12px;font-weight:600;cursor:pointer;">${__('Remove')}</button>
                                </div>
                            </div>
                          </div>
                        </div>`;
                });

                html += `</div>
                    <div class="sbs-drawer-footer" style="padding:16px;border-top:1px solid #e5e7eb;">
                      <div class="sbs-checkout-totals sbs-checkout-totals-compact">
                        <div class="sbs-checkout-total-primary"><strong>${__('Total')}</strong><span class="sbs-checkout-total-amount">${ysMoneyFrom(this._taxParts(totalPrice).total, this._anyPriceVaries())}</span></div>
                        <div class="sbs-checkout-total-duration"><span>${__('Appointment Length')}</span><strong>${this._formatDurationRange(this._cartDurationRange())} ${__('min')}</strong></div>
                      </div>
                      ${this._variesNoteHtml(this._anyPriceVaries())}
                      <button type="button" id="sbs-drawer-checkout-btn"
                              style="width:100%;padding:14px;background:#111;color:#fff;border:none;border-radius:10px;font-size:16px;font-weight:700;cursor:pointer;letter-spacing:.02em;">
                          ${__('Review & Book')}
                      </button>
                    </div>`;

                container.html(html);
                container.off('click', '#sbs-drawer-checkout-btn').on('click', '#sbs-drawer-checkout-btn', function() {
                    self._closeDrawer();
                    self.goToStep(5);
                });
                return;
            }

            // -- CASE B: pendingServices (multi-service in progress, no time yet) --
            if (this.pendingServices.length > 0) {
                // Totals and the count include the service being chosen now; the rows below list committed ones.
                const all = this._servicesWithInProgress();
                const totalDur = this._formatDurationRange(this._appointmentDurationRange(all));
                const totalPric = all.reduce((s, sv) => s + this._optionsPrice(sv.service, sv.options), 0);

                let svcsHtml = '';
                this.pendingServices.forEach((s, idx) => {
                    const svcLabel = this._svcDisplayLabelHtml(s.service, s.options);
                    const staffLabel = s.staff ? this.getFirstName(s.staff.name) : '-';
                    const dur = this._formatDurationRange(this._serviceDurationRange(s));
                    const pric = this._optionsPrice(s.service, s.options);

                    svcsHtml += `
                        <div class="sbs-drawer-detail-row" style="padding:12px 16px;border-bottom:1px solid #f3f4f6;">
                            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;">
                                <div style="flex:1;min-width:0;">
                                    <div style="font-weight:600;font-size:13px;color:#111;">${svcLabel}</div>
                                    <div style="font-size:12px;color:#6b7280;">${staffLabel} - ${dur}min</div>
                                </div>
                                <div style="display:flex;flex-direction:column;align-items:flex-end;gap:4px;flex-shrink:0;">
                                    <span style="font-size:13px;font-weight:700;color:#ec4899;">${ysMoneyFrom(pric, this._priceVaries(s.service, s.options))}</span>
                                    <div style="display:flex;gap:5px;">
                                        <button type="button" class="sbs-drawer-pending-edit" data-idx="${idx}"
                                                style="background:#f0fdf4;color:#15803d;border:1px solid #bbf7d0;border-radius:5px;padding:3px 8px;font-size:11px;font-weight:600;cursor:pointer;">${__('Edit')}</button>
                                        <button type="button" class="sbs-drawer-pending-remove" data-idx="${idx}"
                                                style="background:#fef2f2;color:#dc2626;border:1px solid #fecaca;border-radius:5px;padding:3px 8px;font-size:11px;font-weight:600;cursor:pointer;">${__('Remove')}</button>
                                    </div>
                                </div>
                            </div>
                        </div>`;
                });

                // Date & time row
                let dtHtml = '';
                if (this.selectedDateTime) {
                    const dp = this.selectedDateTime.date.split('-');
                    const d  = new Date(dp[0], dp[1]-1, dp[2]);
                    const ds = d.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, { weekday:'short', month:'short', day:'numeric' });
                    dtHtml = `
                        <div class="sbs-drawer-detail-row" style="padding:12px 16px;border-bottom:1px solid #f3f4f6;display:flex;justify-content:space-between;align-items:center;">
                            <div>
                                <div style="font-size:11px;text-transform:uppercase;color:#9ca3af;font-weight:600;margin-bottom:1px;">${__('Date & Time')}</div>
                                <div style="font-size:13px;font-weight:600;color:#111;">${ds} at ${this._esc(this.selectedDateTime.display)}</div>
                            </div>
                            <button type="button" class="sbs-drawer-progress-edit" data-step="4"
                                    style="background:none;border:1px solid #e5e7eb;border-radius:6px;padding:5px 10px;font-size:12px;cursor:pointer;color:#374151;">${__('Change')}</button>
                        </div>`;
                } else {
                    dtHtml = `
                        <div class="sbs-drawer-detail-row" style="padding:12px 16px;border-bottom:1px solid #f3f4f6;">
                            <div style="font-size:11px;text-transform:uppercase;color:#9ca3af;font-weight:600;margin-bottom:1px;">${__('Date & Time')}</div>
                            <div style="font-size:13px;color:#9ca3af;">${__('Select a time to continue')}</div>
                        </div>`;
                }

                const hasTime = !!this.selectedDateTime;
                const reviewBtn = hasTime
                    ? `<button type="button" id="sbs-drawer-review-btn" style="width:100%;padding:13px;background:#111;color:#fff;border:none;border-radius:10px;font-size:15px;font-weight:700;cursor:pointer;margin-top:12px;">Review &amp; Book</button>`
                    : '';

                container.html(`
                    <div style="padding:14px 16px 6px;">
                        <h3 style="margin:0 0 2px;font-size:16px;font-weight:700;">${this._esc(__('Your appointment'))}</h3>
                        <div style="font-size:12px;color:#9ca3af;">${all.length} ${all.length > 1 ? __('services') : __('service')} &middot; ${__('Appointment Length: %s min').replace('%s', totalDur)}</div>
                    </div>
                    ${svcsHtml}${this._drawerInProgressRowHtml()}
                    ${dtHtml}
                    <div class="sbs-drawer-footer" style="padding:14px 16px;display:flex;justify-content:space-between;align-items:center;border-top:1px solid #f3f4f6;">
                        <span style="font-size:14px;color:#6b7280;">${__('Appointment Length: %s min').replace('%s', totalDur)}</span>
                        <span style="font-size:17px;font-weight:700;color:#ec4899;">${ysMoneyFrom(this._taxParts(totalPric).total, this._anyPriceVaries())}</span>
                    </div>
                    ${this._anyPriceVaries() ? '<div style="padding:0 16px 12px;">' + this._variesNoteHtml(true) + '</div>' : ''}
                    ${hasTime ? `<div style="padding:0 16px 16px;">${reviewBtn}</div>` : ''}
                `);

                // Bind pending service edit/remove
                container.off('click.pendingDrawer').on('click.pendingDrawer', '.sbs-drawer-pending-edit', function() {
                    const idx = parseInt($(this).data('idx'));
                    self._closeDrawer();
                    self._editPendingService(idx);
                }).on('click.pendingDrawer', '.sbs-drawer-pending-remove', function() {
                    const idx2 = parseInt($(this).data('idx'));
                    self._closeDrawer();
                    self._removePendingService(idx2);
                }).on('click.pendingDrawer', '#sbs-drawer-review-btn', function() {
                    self._closeDrawer();
                    self.goToStep(5);
                }).on('click.pendingDrawer', '.sbs-drawer-progress-edit', function() {
                    const targetStep = parseInt($(this).data('step'));
                    self._closeDrawer();
                    self.goToStep(targetStep, true);
                });
                return;
            }

            // -- CASE C: Single service in-progress (steps 1-3) ---------------
            const priceVal = this._getCurrentPrice();
            const durVal   = this._getCurrentDuration();
            const rows = [];

            rows.push(`<div style="padding:16px 16px 8px;"><h3 style="margin:0 0 4px;font-size:16px;font-weight:700;">${this._esc(__('Your appointment'))}</h3></div>`);

            if (this.selectedService) {
                const svcLabel = this.selectedService.category
                    ? this.selectedService.category + ' - ' + this.selectedService.name
                    : this.selectedService.name;
                rows.push(`
                    <div class="sbs-drawer-detail-row" style="display:flex;align-items:center;justify-content:space-between;padding:12px 16px;border-bottom:1px solid #f3f4f6;">
                      <div>
                        <div style="font-size:11px;text-transform:uppercase;color:#9ca3af;font-weight:600;letter-spacing:.05em;margin-bottom:2px;">${__('Service')}</div>
                        <div style="font-weight:600;font-size:14px;">${svcLabel}</div>
                      </div>
                      <div style="display:flex;gap:6px;">
                        <button type="button" class="sbs-drawer-progress-edit" data-step="1"
                                style="background:none;border:1px solid #e5e7eb;border-radius:6px;padding:5px 10px;font-size:12px;cursor:pointer;color:#374151;">${__('Edit')}</button>
                        <button type="button" class="sbs-drawer-del-service"
                                style="background:none;border:1px solid #fecaca;border-radius:6px;padding:5px 8px;font-size:12px;cursor:pointer;color:#dc2626;">${__('Remove')}</button>
                      </div>
                    </div>`);
            } else {
                rows.push(`<div class="sbs-drawer-detail-row" style="padding:12px 16px;border-bottom:1px solid #f3f4f6;color:#9ca3af;font-size:14px;">Select a service to get started</div>`);
            }

            // Hide the generic Square "Regular" variation here as well.
            const drawerOptions = this._filterOptNames(this.selectedOptions, this.selectedService);
            if (drawerOptions.length > 0) {
                const optText = drawerOptions.map(o => this._esc(o.name)).join(', ');
                rows.push(`
                    <div class="sbs-drawer-detail-row" style="display:flex;align-items:center;justify-content:space-between;padding:12px 16px;border-bottom:1px solid #f3f4f6;">
                      <div>
                        <div style="font-size:11px;text-transform:uppercase;color:#9ca3af;font-weight:600;letter-spacing:.05em;margin-bottom:2px;">${__('Options')}</div>
                        <div style="font-weight:500;font-size:14px;">${optText}</div>
                      </div>
                      <div style="display:flex;gap:6px;">
                        <button type="button" class="sbs-drawer-progress-edit" data-step="2"
                                style="background:none;border:1px solid #e5e7eb;border-radius:6px;padding:5px 10px;font-size:12px;cursor:pointer;color:#374151;">${__('Edit')}</button>
                        <button type="button" class="sbs-drawer-del-options"
                                style="background:none;border:1px solid #fecaca;border-radius:6px;padding:5px 8px;font-size:12px;cursor:pointer;color:#dc2626;">${__('Remove')}</button>
                      </div>
                    </div>`);
            }

            if (this.selectedStaff) {
                rows.push(`
                    <div class="sbs-drawer-detail-row" style="display:flex;align-items:center;justify-content:space-between;padding:12px 16px;border-bottom:1px solid #f3f4f6;">
                      <div>
                        <div style="font-size:11px;text-transform:uppercase;color:#9ca3af;font-weight:600;letter-spacing:.05em;margin-bottom:2px;">${this._staffTitleCase()}</div>
                        <div style="font-weight:500;font-size:14px;">${this._esc(__('with %s').replace('%s', this.selectedStaff.name))}</div>
                      </div>
                      <button type="button" class="sbs-drawer-progress-edit" data-step="3"
                              style="background:none;border:1px solid #e5e7eb;border-radius:6px;padding:5px 10px;font-size:12px;cursor:pointer;color:#374151;">${__('Change')}</button>
                    </div>`);
            }

            if (priceVal > 0 || durVal > 0) {
                rows.push(`
                    <div class="sbs-drawer-footer" style="padding:14px 16px;display:flex;justify-content:space-between;align-items:center;border-top:1px solid #f3f4f6;margin-top:4px;">
                      <span style="font-size:13px;color:#6b7280;">${durVal > 0 ? durVal + ' ' + __('min') : ''}</span>
                      <span style="font-size:17px;font-weight:700;color:#ec4899;">${ysMoneyFrom(this._taxParts(priceVal).total, this._anyPriceVaries())}</span>
                    </div>
                    ${this._anyPriceVaries() ? '<div style="padding:0 16px 12px;">' + this._variesNoteHtml(true) + '</div>' : ''}`);
            }

            container.html(rows.join(''));

            container.off('click.drawerC').on('click.drawerC', '.sbs-drawer-progress-edit', function() {
                const targetStep = parseInt($(this).data('step'));
                self._closeDrawer();
                if (targetStep === 2) { self.goToStep(2, true); self.loadServiceOptions(); }
                else if (targetStep === 3) { self.goToStep(3); self.loadAvailableStaff(); }
                else { self.goToStep(targetStep, true); }
            }).on('click.drawerC touchend.drawerC', '.sbs-drawer-del-service', function(e) {
                e.preventDefault();
                e.stopPropagation();
                const lastTouch = $(this).data('sbsLastTouch') || 0;
                if (e.type === 'touchend') {
                    $(this).data('sbsLastTouch', Date.now());
                } else if (Date.now() - lastTouch < 700) {
                    return;
                }
                self._confirmDrawerRemoval('service');
            }).on('click.drawerC touchend.drawerC', '.sbs-drawer-del-options', function(e) {
                e.preventDefault();
                e.stopPropagation();
                const lastTouch = $(this).data('sbsLastTouch') || 0;
                if (e.type === 'touchend') {
                    $(this).data('sbsLastTouch', Date.now());
                } else if (Date.now() - lastTouch < 700) {
                    return;
                }
                self._confirmDrawerRemoval('options');
            });
        },

        _confirmDrawerRemoval(action) {
            const self = this;
            const isService = action === 'service';
            $('#sbs-confirm-overlay').remove();
            const title = isService ? __('Remove this service?') : __('Remove these options?');
            const body = isService
                ? __('This will clear the service, options, staff, and time for this appointment.')
                : __('This will clear the selected options for this service.');
            const $overlay = $(`
                <div id="sbs-confirm-overlay" role="dialog" aria-modal="true" aria-labelledby="sbs-drawer-confirm-title" aria-describedby="sbs-drawer-confirm-description" style="
                    position:fixed;inset:0;background:rgba(17,24,39,.52);z-index:99999;
                    display:flex;align-items:center;justify-content:center;padding:18px;">
                  <div style="background:#fff;border-radius:18px;padding:24px;max-width:360px;width:100%;box-shadow:0 24px 70px rgba(17,24,39,.28);">
                    <h3 id="sbs-drawer-confirm-title" style="margin:0 0 8px;font-size:20px;font-weight:800;color:#111827;">${title}</h3>
                    <p id="sbs-drawer-confirm-description" style="margin:0 0 20px;color:#6b7280;font-size:14px;line-height:1.5;">${body}</p>
                    <div style="display:flex;gap:12px;">
                      <button type="button" id="sbs-confirm-cancel" style="flex:1;min-height:46px;background:#fff;color:#374151;border:1px solid #d8dde6;border-radius:999px;cursor:pointer;font-size:14px;font-weight:800;">${__('Keep it')}</button>
                      <button type="button" id="sbs-confirm-delete" style="flex:1;min-height:46px;background:#dc2626;color:#fff;border:none;border-radius:999px;cursor:pointer;font-size:14px;font-weight:800;">${__('Remove')}</button>
                    </div>
                  </div>
                </div>`);
            $('body').append($overlay);
            let release = function() {};
            const close = function() { $overlay.remove(); release(); };
            release = ysFocusTrap($overlay, close);
            $overlay.on('click touchend', '#sbs-confirm-cancel', function(e) {
                e.preventDefault();
                e.stopPropagation();
                close();
            });
            $overlay.on('click touchend', '#sbs-confirm-delete', function(e) {
                e.preventDefault();
                e.stopPropagation();
                close();
                if (isService) {
                    self.selectedService = null;
                    self.selectedCategory = null;
                    self.selectedOptions = [];
                    self.selectedStaff = null;
                    self.selectedDateTime = null;
                    $('#sbs-selected-service-id, #sbs-selected-staff-id, #sbs-selected-start-at, #sbs-selected-options').val('');
                    self._closeDrawer();
                    self._saveSession();
                    self.goToStep(1, true);
                } else {
                    self.selectedOptions = [];
                    $('#sbs-selected-options').val('');
                    self._closeDrawer();
                    self.updateSummary();
                    self._updateMobileCartBar();
                    self._saveSession();
                }
            });
        },

        submitBooking() {
            if (this._checkoutLoading) return;
            this._checkoutLoading=true;
            const $buttons=$('.sbs-btn-submit').prop('disabled',true);
            this._loadFeatureChunk('checkout').then(()=>{
                this._checkoutLoading=false;$buttons.prop('disabled',false);this.submitBooking();
            }).catch(error=>{
                this._checkoutLoading=false;$buttons.prop('disabled',false);this._showToast(error.message,'error');
            });
        },

        addToCart() {
            if (this._pendingAdd) return;
            this._pendingAdd = true;

            // Build one cart item from ALL pendingServices + shared dateTime
            const services = this.pendingServices.length > 0
                ? [...this.pendingServices]
                : [{ service: { ...this.selectedService },
                     options: [...this.selectedOptions],
                     staff: this.selectedStaff,
                     eligibleStaffIds: (this.selectedService && this.selectedService._eligibleStaffIds) || [],
                     designAttachmentId: this.designUploadAttachmentId || 0,
                     designUploadToken: this.designUploadToken || '',
                     designImageUrl: this.designUploadImageUrl || '',
                     designFileName: this.designUploadFileName || '' }];

            const cartItem = {
                services: services,      // array of {service, options, staff}
                dateTime: this.selectedDateTime,
                // Convenience aliases for single-service backward compat
                service:  services[0].service,
                options:  services[0].options,
                staff:    services[0].staff,
            };
            this.bookingCart.push(cartItem);

            // Reset everything for next appointment
            this.pendingServices  = [];
            this._nextGuestLabel  = null;
            this._guestCount      = 0;
            this.selectedService  = null;
            this.selectedCategory = null;
            this.selectedOptions  = [];
            this.selectedStaff    = null;
            this.selectedDateTime = null;

            this.renderCart();
            this._renderGuestContactFields();
            this._saveSession();
            setTimeout(() => { this._pendingAdd = false; }, 300);
        },
        
        renderCart() {
            const container = $('#sbs-booking-cart-list');
            if (!container.length) return;

            const MAX_APPOINTMENTS = 2;
            // Show/hide the Add Another Appointment button based on limit and mode
            const $addAnotherBtn = $('#sbs-add-another-appt-btn');
            if (!yatoonData.multiApptEnabled || this.bookingCart.length >= MAX_APPOINTMENTS) {
                $addAnotherBtn.hide();
            } else {
                $addAnotherBtn.show();
            }
            
            if (this.bookingCart.length === 0) {
                const hasInProgressService = !!this.selectedService || (this.pendingServices || []).length > 0;
                const $empty = $('<div class="sbs-cart-empty-state" style="text-align:center;padding:28px 16px;"></div>');
                $('<p style="font-size:14px;font-weight:600;color:#374151;margin:0 0 14px;"></p>')
                    .text(hasInProgressService ? __('Pick a date and available time.') : __('Pick a service to begin'))
                    .appendTo($empty);
                $('<button type="button" class="sbs-cart-empty-action" style="min-height:44px;padding:10px 20px;border:0;border-radius:999px;background:var(--primary-color,#ec4899);color:#fff;font-size:14px;font-weight:700;cursor:pointer;"></button>')
                    .text(hasInProgressService ? __('Choose a time') : __('Choose service'))
                    .appendTo($empty);
                container.empty().append($empty);
                this._applyConfirmBtn();
                return;
            }
            
            let html = '';
            let totalPrice = 0;
            let totalDuration = 0;
            
            this.bookingCart.forEach((item, index) => {
                const price    = this.getItemPrice(item);
                const duration = this._getItemVisitDuration(item);
                totalPrice    += price;
                totalDuration += duration;
                const dateParts = item.dateTime.date.split('-');
                const dateObj   = new Date(dateParts[0], dateParts[1] - 1, dateParts[2]);
                const dateStr   = dateObj.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, { month:'short', day:'numeric' });
                const title = this.bookingCart.length === 1 ? __('Appointment details') : `Appointment ${index + 1}`;

                // Build services rows with guest labels + read-only staff confirmation.
                const services = item.services || [{ service: item.service, options: item.options, staff: item.staff }];
                const hasPeople = services.some(s => s.guestLabel && s.guestLabel !== 'Me');
                let servicesHtml = '';
                const self2 = this;
                services.forEach((s, si) => {
                    const svcLabel = self2._svcDisplayLabelHtml(s.service, s.options);
                    const gLabel   = s.guestLabel || '';
                    const safeGLabel = self2._esc(self2._displayGuestLabel(gLabel));
                    const badge    = (hasPeople || gLabel) && gLabel
                        ? `<span style="display:inline-block;background:${gLabel === 'Me' ? '#dbeafe' : '#dcfce7'};color:${gLabel === 'Me' ? '#1d4ed8' : '#16a34a'};border-radius:4px;font-size:10px;font-weight:700;padding:1px 5px;margin-right:4px;">${safeGLabel}</span>`
                        : '';
                    const badgeSep = badge ? `<span style="color:#9ca3af;margin-right:4px;">-</span>` : '';
                    const staffName = self2._staffDisplayName(s.staff && s.staff.name);
                    servicesHtml += `<div style="margin-bottom:8px;font-size:13px;color:#374151;" data-cart-idx="${index}" data-svc-idx="${si}">
                        <div class="sbs-review-service-row">${badge}${badgeSep}<strong class="sbs-review-service-name">${svcLabel}</strong></div>
                        <div style="margin-top:3px;"><span class="sbs-review-staff-name">${self2._esc(staffName)}</span></div>
                    </div>`;
                });

                html += `
                    <div class="sbs-cart-item" style="border:1px solid #e5e7eb;border-radius:8px;padding:16px;margin-bottom:12px;background:#fff;">
                        <div style="display:flex;justify-content:space-between;align-items:start;margin-bottom:10px;">
                            <h4 style="margin:0;font-size:16px;font-weight:600;">${title}</h4>
                            <div style="display:flex;gap:8px;">
                                <button type="button" class="sbs-cart-edit" data-index="${index}" style="background:#e0e7ff;color:#4338ca;border:none;padding:4px 12px;border-radius:4px;cursor:pointer;font-size:12px;font-weight:500;">${__('Edit')}</button>
                                <button type="button" class="sbs-cart-remove" data-index="${index}" style="background:#fee;color:#dc2626;border:none;padding:4px 12px;border-radius:4px;cursor:pointer;font-size:12px;">${__('Remove')}</button>
                            </div>
                        </div>
                        ${servicesHtml}
                        <p style="margin:8px 0 0;font-size:13px;color:#6b7280;line-height:1.45;">${this._formatItemTimeRange(item, dateStr)}${this._clientTimeRange(item) ? `<br><span class="sbs-client-time">${this._clientTimeRange(item)}</span>` : ''}<br><span>${__('Appointment Length: %s min').replace('%s', this._displayItemDuration(item))}</span></p>
                        <div style="font-size:18px;font-weight:700;color:#ec4899;margin-top:8px;">${ysMoneyFrom(price, this._itemPriceVaries(item))}</div>
                    </div>`;
            });
            
            html += `<div class="sbs-checkout-totals sbs-cart-summary-totals">
                <div class="sbs-checkout-total-primary"><strong>${__('Total')}</strong><span class="sbs-checkout-total-amount">${ysMoneyFrom(this._taxParts(totalPrice).total, this._anyPriceVaries())}</span></div>
                <div class="sbs-checkout-total-duration"><span>${__('Appointment Length')}</span><strong>${this._formatDurationRange(this._cartDurationRange())} ${__('min')}</strong></div>
                ${this._variesNoteHtml(this._anyPriceVaries())}
            </div>`;
            
            container.html(html);
            container.off('change.cartStaff');

            this._applyConfirmBtn();
            this._updateMobileCartBar();
        },
        
        _updateMobileCartBar() {
            // -- Determine if we have anything worth showing ------------------
            const hasPending  = this.pendingServices.length > 0;
            const hasService  = !!this.selectedService;
            const hasCart     = this.bookingCart.length > 0;
            const hasAnything = hasPending || hasService || hasCart;

            // Hide bar completely when nothing is selected yet.
            if (!hasAnything) {
                this._hideMobileCartBar();
                return;
            }

            // -- Calculate totals ---------------------------------------------
            let totalPrice = 0, totalDuration = 0, nameText = '', metaText = '';
            const publicStep = this._publicStepMeta(this.currentStep);
            const stepLabel = __('Step') + ' ' + publicStep.current + '/' + publicStep.total;

            if (hasCart) {
                // Completed cart items
                let serviceCount = 0;
                this.bookingCart.forEach(item => {
                    totalPrice    += this.getItemPrice(item);
                    totalDuration += this._getItemVisitDuration(item);
                    serviceCount  += (item.services && item.services.length) ? item.services.length : 1;
                });
                nameText = __('Selected services');
                metaText = __('Tap to view cart');

            } else if (hasPending) {
                // Multi-service in progress
                this.pendingServices.forEach(s => {
                    totalPrice += this._optionsPrice(s.service, s.options);
                });
                totalDuration = this._durationByGuest(this.pendingServices).totalDuration;
                const pendingCount = this.pendingServices.length;
                nameText = __('Selected services');
                const pendingParts = [];
                if (totalPrice > 0)    pendingParts.push(ysMoneyFrom(this._taxParts(totalPrice).total, this._anyPriceVaries()));
                if (totalDuration > 0) pendingParts.push(__('Appointment Length: %s min').replace('%s', this._formatDurationRange(this._appointmentDurationRange(this.pendingServices))));
                pendingParts.push(stepLabel);
                metaText = __('Tap to view cart');

            } else if (hasService) {
                // Single service in progress
                const { duration, price } = this._calcDurationPrice();
                const svc = this.selectedService;
                nameText = __('Selected service');
                const parts = [];
                if (price > 0)    parts.push(ysMoneyFrom(price, this._anyPriceVaries()));
                if (duration > 0) parts.push(this._formatDurationRange(this._serviceDurationRange({ service: this.selectedService, options: this.selectedOptions, staff: this.selectedStaff })) + ' ' + __('min'));
                parts.push(stepLabel);
                metaText = __('Tap to view cart');
                if (this.currentStep === 2) {
                    const issue = this._optionSelectionIssue();
                    if (issue) {
                        nameText = __('Choose an option');
                        metaText = issue.message;
                    }
                }
            }

            // -- Show "Review & Book" button if time is selected --------------
            const hasTime = !!this.selectedDateTime;
            const $nextBtn = $('#sbs-cart-next-btn');
            const $sidebarNextBtn = $('#sbs-sidebar-next-btn');
            $nextBtn.add($sidebarNextBtn)
                .attr('aria-disabled', 'false')
                .removeClass('is-disabled');
            const needsOptionChoice = this.currentStep === 2 && !!this._optionSelectionIssue();
            const itemCount = hasCart
                ? this.bookingCart.reduce((count, item) => count + ((item.services && item.services.length) ? item.services.length : 1), 0)
                : (hasPending ? this._servicesWithInProgress().length : 1);
            // 4750: was `this.currentStep >= 2`, which left step 1 (still
            // picking services) on the longer, fixed "Selected services"
            // string above. On an iPhone SE-width screen that string alone
            // is wider than the space #sbs-cart-info has once the avatar
            // badge and Tap-to-view-cart meta line are accounted for, so it
            // clipped to "Selected serv..." - a real customer saw exactly
            // that. The count-based label used on every later step is
            // shorter and was already implemented for exactly this box, so
            // step 1 now gets it too instead of a special-cased fix.
            if (itemCount > 0) {
                nameText = (itemCount === 1 ? __('%s service') : __('%s services')).replace('%s', itemCount);
                const barServices = hasCart
                    ? this.bookingCart.flatMap((item) => item.services && item.services.length ? item.services : [{ service: item.service, guestLabel: item.guestLabel || 'Me' }])
                    : (hasPending ? this._servicesWithInProgress() : [{ service: this.selectedService, guestLabel: this._nextGuestLabel || 'Me' }]);
                const peopleCount = this._peopleCount(barServices);
                metaText = this.currentStep === 5
                    ? __('Review details')
                    : (peopleCount > 1 ? __('%s people · Tap cart').replace('%s', peopleCount) : __('Tap cart'));
            }
            $('#sbs-cart-back-btn').toggle(this.currentStep > 1);
            $('#sbs-cart-expand-btn').toggle(this.currentStep !== 2 && this.currentStep !== 5);
            $('#sbs-mobile-cart-bar')
                .removeClass('sbs-unified-step-1 sbs-unified-step-2 sbs-unified-step-3 sbs-unified-step-4 sbs-unified-step-5 sbs-needs-choice')
                .addClass('sbs-unified-step-' + this.currentStep)
                .toggleClass('sbs-needs-choice', needsOptionChoice);
            if ((hasPending || hasService) && hasTime) {
                $nextBtn.prop('disabled', false).text(__('Review & Book')).show();
                $sidebarNextBtn.prop('disabled', false).text(__('Review & Book')).show();
            } else if (hasCart) {
                $nextBtn.prop('disabled', false).text(this.currentStep === 5 ? __('Book Now') : __('Checkout')).show();
                $sidebarNextBtn.prop('disabled', false).text(this.currentStep === 5 ? __('Book Now') : __('Checkout')).show();
            } else if (this.currentStep === 1 && hasPending) {
                $nextBtn.prop('disabled', false).text(__('Continue')).show();
                $sidebarNextBtn.prop('disabled', false).text(__('Continue')).show();
            } else if (this.currentStep === 2 && hasService) {
                $nextBtn
                    .prop('disabled', false)
                    .attr('aria-disabled', needsOptionChoice ? 'true' : 'false')
                    .toggleClass('is-disabled', needsOptionChoice)
                    .text(__('Continue'))
                    .show();
                $sidebarNextBtn
                    .prop('disabled', false)
                    .attr('aria-disabled', needsOptionChoice ? 'true' : 'false')
                    .toggleClass('is-disabled', needsOptionChoice)
                    .text(__('Continue'))
                    .show();
            } else if (this.currentStep === 3 && hasService) {
                $nextBtn
                    .prop('disabled', !this.selectedStaff)
                    .text(__('Continue'))
                    .show();
                $sidebarNextBtn
                    .prop('disabled', !this.selectedStaff)
                    .text(__('Continue'))
                    .show();
            } else if (this.currentStep === 3 && hasPending) {
                $nextBtn.prop('disabled', false).text(__('Choose Time')).show();
                $sidebarNextBtn.prop('disabled', false).text(__('Choose Time')).show();
            } else if (this.currentStep === 4 && (hasPending || hasService)) {
                // Not truly disabled: a tap guides the customer to the date and time choices.
                $nextBtn.prop('disabled', false).attr('aria-disabled', 'true').text(__('Pick a Time')).show();
                $sidebarNextBtn.prop('disabled', false).attr('aria-disabled', 'true').text(__('Pick a Time')).show();
            } else {
                $nextBtn.prop('disabled', false).hide();
                if (this.currentStep !== 2) {
                    $sidebarNextBtn.prop('disabled', false).hide();
                }
            }

            const mobileConfirmLabel = window.matchMedia && window.matchMedia('(max-width: 768px)').matches
                ? __('Confirm') : __('Confirm Booking');
            const unifiedLabel = this.currentStep === 4
                ? (hasTime ? __('Review booking') : __('Pick a time'))
                : (this.currentStep === 5 || hasTime || hasCart ? mobileConfirmLabel : __('Continue'));
            const isCheckoutAction = this.currentStep === 4
                ? hasTime
                : (this.currentStep === 5 || hasTime || hasCart);
            $nextBtn.attr('data-checkout-action', isCheckoutAction ? '1' : '0');
            $sidebarNextBtn.attr('data-checkout-action', isCheckoutAction ? '1' : '0');
            if ($nextBtn.is(':visible')) $nextBtn.text(unifiedLabel);
            if ($sidebarNextBtn.is(':visible')) $sidebarNextBtn.text(unifiedLabel);
            $nextBtn.attr('aria-label', isCheckoutAction && this.currentStep !== 4 ? __('Confirm booking') : unifiedLabel);
            if (this.currentStep === 5 && this._bookingRecoveryState && !this._bookingRecoveryState.safeToRetry) {
                const recoveryLabel = this._bookingRecoveryState.uncertain || this._bookingRecoveryState.confirmedCount
                    ? __('Check booking status') : __('Review appointment');
                $nextBtn.text(recoveryLabel).attr('aria-label', recoveryLabel);
                $sidebarNextBtn.text(recoveryLabel).attr('aria-label', recoveryLabel);
            }

            // Keep the chosen appointment time visible without opening the cart.
            // A second appointment being built must not inherit the first one's time.
            let chosenTime = this.selectedDateTime;
            if (!hasPending && !hasService && this.bookingCart.length === 1) {
                chosenTime = this.bookingCart[0].dateTime;
            }
            if (chosenTime && chosenTime.date && chosenTime.display) {
                const dateParts = String(chosenTime.date).split('-');
                const date = new Date(Number(dateParts[0]), Number(dateParts[1]) - 1, Number(dateParts[2]));
                metaText = date.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, { month: 'short', day: 'numeric' }) + ' · ' + chosenTime.display;
            }
            $('#sbs-cart-info').attr('aria-label', __('View selected services') + ': ' + nameText + (metaText ? ', ' + metaText : ''));
            $('#sbs-cart-name').text(nameText || __('Booking in progress'));
            $('#sbs-cart-meta').text(metaText);
            $('#sbs-cart-avatar').html('<span class="sbs-cart-icon" aria-hidden="true"></span><span class="sbs-cart-count">' + itemCount + '</span>');
            $('#sbs-mobile-cart-bar').css('display', this.currentStep === 2 ? 'grid' : 'flex').addClass('sbs-bar-visible');
            this._notifyCartBarState(true);

            // Push the widget's own content up so the fixed bar never covers it.
            this._syncCartBarSpacing();
        },

        // Tells any other widget on the page (currently: the AI concierge
        // launcher, see yatoon-concierge-4766.js, Pro only) whether this
        // widget's own fixed mobile action bar is on screen. The concierge
        // floats in the same corner independently of this widget, so it has
        // no other way to know it would otherwise sit on top of a scrolled
        // service/staff/time card. Firing on every _updateMobileCartBar()
        // call (not only on change) is deliberate and cheap: the listener
        // only toggles a class, so a redundant call costs nothing and there
        // is no state to drift. Harmless on Free, which has no concierge to
        // listen for it.
        _notifyCartBarState(visible) {
            document.dispatchEvent(new CustomEvent('yatoon:cartbar', { detail: { visible: !!visible } }));
        },

        // 4752: single choke point for hiding the mobile cart bar. Before this,
        // a couple of call sites (booking-success completion, reset()/"Book
        // Again") hid the bar by manipulating its DOM classes/style directly,
        // bypassing _notifyCartBarState(). If the AI concierge launcher had
        // been hidden behind the cart bar (yatoon-concierge-*.js listens for
        // the 'yatoon:cartbar' event), it never heard that the bar went away
        // and stayed hidden for the rest of that page load - e.g. right after
        // a customer finishes booking, or clicks "Book Again". Every place
        // that hides the bar should call this instead of touching the DOM/
        // notifying separately, so the two can never drift out of sync again.
        _hideMobileCartBar() {
            $('#sbs-mobile-cart-bar').removeClass('sbs-bar-visible').css('display', 'none');
            this._clearCartBarSpacing();
            this._notifyCartBarState(false);
        },

        // FIX (mobile Chrome overscroll blank-space bug): keeps the widget
        // container's bottom padding in sync with the *actual* rendered height
        // of the fixed mobile cart bar via ResizeObserver, instead of guessing
        // with a fixed setTimeout(300). Scoped to .sbs-booking-container
        // (not <body>), so it never inflates the surrounding page/theme and
        // never leaves stray, oversized blank space when mobile Chrome's
        // address bar hides/shows mid-scroll.
        _syncCartBarSpacing() {
            const barEl = document.getElementById('sbs-mobile-cart-bar');
            const $container = $('.sbs-booking-container');
            if (!barEl || !$container.length) return;

            const apply = () => {
                const barH = barEl.offsetHeight || 70;
                // CSS floats the bar ~10px off the bottom edge on mobile;
                // include that gap so nothing is under- or over-reserved.
                const bottomGap = 10;
                $container.css('padding-bottom', (barH + bottomGap) + 'px');
                document.documentElement.style.setProperty('--sbs-mobile-bar-height', barH + 'px');
            };

            apply();

            if (typeof ResizeObserver !== 'undefined') {
                if (this._cartBarRO) this._cartBarRO.disconnect();
                this._cartBarRO = new ResizeObserver(apply);
                this._cartBarRO.observe(barEl);
            } else {
                // Fallback for very old browsers without ResizeObserver
                setTimeout(apply, 300);
            }
        },

        // Undo _syncCartBarSpacing(): stop observing and remove any reserved
        // space (also cleans up stale `body` padding left by the old code).
        _clearCartBarSpacing() {
            if (this._cartBarRO) { this._cartBarRO.disconnect(); this._cartBarRO = null; }
            $('.sbs-booking-container').css('padding-bottom', '');
            $('body').css('padding-bottom', '');
        },
        
        // Confirm before removing - avoids accidental deletion
        _confirmRemove(index, isMobile) {
            const self = this;
            // Build a simple inline confirmation overlay
            const $overlay = $(`
                <div id="sbs-confirm-overlay" role="dialog" aria-modal="true" aria-labelledby="sbs-remove-appointment-title" aria-describedby="sbs-remove-appointment-description" style="
                    position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:99999;
                    display:flex;align-items:center;justify-content:center;padding:16px;">
                  <div style="background:#fff;border-radius:12px;padding:28px 24px;max-width:340px;width:100%;text-align:center;box-shadow:0 8px 32px rgba(0,0,0,.2);">
                    <div style="font-size:28px;margin-bottom:12px;">!</div>
                    <h3 id="sbs-remove-appointment-title" style="margin:0 0 8px;font-size:18px;font-weight:700;">${__('Remove this appointment?')}</h3>
                    <p id="sbs-remove-appointment-description" style="margin:0 0 20px;color:#6b7280;font-size:14px;">${__("This can't be undone. You'll need to re-add the service if you change your mind.")}</p>
                    <div style="display:flex;gap:12px;">
                      <button type="button" id="sbs-confirm-cancel" style="flex:1;padding:12px;background:#f3f4f6;color:#374151;border:none;border-radius:8px;cursor:pointer;font-size:14px;font-weight:600;">${__('Keep it')}</button>
                      <button type="button" id="sbs-confirm-delete" style="flex:1;padding:12px;background:#dc2626;color:#fff;border:none;border-radius:8px;cursor:pointer;font-size:14px;font-weight:600;">${__('Yes, remove')}</button>
                    </div>
                  </div>
                </div>`);
            $('body').append($overlay);
            let release = function() {};
            const close = function() { $overlay.remove(); release(); };
            release = ysFocusTrap($overlay, close);
            $overlay.on('click', '#sbs-confirm-cancel', close);
            $overlay.on('click', '#sbs-confirm-delete', function() {
                close();
                self.removeFromCart(index);
                if (isMobile) self._renderMobileCart();
            });
        },

        // FIX: removeFromCart - proper cleanup, no localStorage persistence
        removeFromCart(index) {
            this.bookingCart.splice(index, 1);
            this._saveSession();
            this.renderCart();              // updates step-5 Your Appointments list
            this._updateMobileCartBar();
            this.updateSummary();           // ALWAYS sync the right sidebar (all steps)

            // If the user is on step 4 (date/time picker), reload the time slots
            // so busy-staff indicators reflect the updated cart immediately.
            if (this.currentStep === 4) {
                // 4.6.2: removing a cart item frees its staff, so the visible
                // range's density changed too.
                this.loadAvailabilityDensity(true);
                const selDate = $('.sbs-day-button.selected').data('date')
                    || $('.sbs-day-button.active').data('date');
                if (selDate) {
                    this.loadAvailableTimes(selDate);
                }
            }

            if (this.currentStep === 5) {
                if (this.bookingCart.length === 0) {
                    this._closeDrawer();
                    this.selectedService = null;
                    this.selectedCategory = null;
                    this.selectedOptions = [];
                    this.selectedStaff = null;
                    this.selectedDateTime = null;
                    this.pendingServices = [];
                    this.goToStep(1, true);
                    return;
                }
                this.updateSummaryForCheckout(); // also refresh checkout sidebar view
                // Reset submit button in case it was left disabled from a failed attempt
                const $btn = $('.sbs-btn-submit');
                if ($btn.prop('disabled')) {
                    $btn.prop('disabled', false);
                    this._applyConfirmBtn();
                }
            }
        },
        
        editCartItem(index) {
            if (this._bookingRecoveryState && (this._bookingRecoveryState.uncertain || this._bookingRecoveryState.confirmedCount)) {
                this._showBookingRecovery(this._bookingRecoveryState);
                return;
            }
            const item = this.bookingCart[index];
            if (!item) return;
            this._clearBookingRecovery();
            if (item.services && item.services.length > 1) {
                this.bookingCart.splice(index, 1);
                this.pendingServices = item.services.map(service => ({ ...service, options: [...(service.options || [])] }));
                this.selectedService = null;
                this.selectedOptions = [];
                this.selectedStaff = null;
                this.selectedDateTime = null;
                $('#sbs-selected-start-at').val('');
                this.renderCart();
                this.updateSummary();
                this.goToStep(4, true);
                this._saveSession();
                return;
            }
            // Restore item to "current selection" and let user re-book
            this.bookingCart.splice(index, 1);
            this.selectedService  = { ...item.service };
            this.selectedCategory = item.service.category || null;
            this.selectedOptions  = [...item.options];
            this.selectedStaff    = item.staff;
            const itemDesign = item.services && item.services[0] ? item.services[0] : item;
            this.designUploadAttachmentId = parseInt(itemDesign.designAttachmentId || 0, 10) || 0;
            this.designUploadToken = String(itemDesign.designUploadToken || '');
            this.designUploadImageUrl = String(itemDesign.designImageUrl || '');
            this.designUploadFileName = String(itemDesign.designFileName || '');
            this.selectedDateTime = null;
            this.renderCart();
            this.updateSummary();
            this.goToStep(2);
            this.loadServiceOptions();
        },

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
                    weekStart.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, rangeOpts) + ' - ' +
                    weekEnd.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, rangeOpts)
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
                        <span class="sbs-day-month" aria-hidden="true">${date.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, { month: 'short' })}</span>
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
        },

        reset() {
            this.currentStep    = 1;
            this.selectedService  = null;
            this.selectedCategory = null;
            this.selectedOptions  = [];
            this.selectedStaff    = null;
            this.selectedDateTime = null;
            this.bookingCart      = [];
            this._bookingAttemptReference = '';
            this._bookingAttemptFingerprint = '';
            this._pendingAdd      = false;
            this.bookingConfirmed = false;
            this.designUploadAttachmentId = 0;
            this.designUploadToken = '';
            this.designUploadInProgress = false;
            this.designUploadImageUrl = '';
            this.designUploadFileName = '';
            
            $('#sbs-customer-form')[0].reset();
            $('#sbs-selected-service-id, #sbs-selected-staff-id, #sbs-selected-start-at, #sbs-selected-options').val('');
            this._closeDrawer();
            this._hideMobileCartBar();
            $('#sbs-cart-name').text(__('Selected services'));
            $('#sbs-cart-meta').text(__('Tap to view cart'));
            $('.sbs-step-success').hide();
            this._clearSession(); // user is resetting - wipe saved state
            this.goToStep(1);
        },
        
        getNextDayName() {
            const tomorrow = ysSiteNow();
            tomorrow.setDate(tomorrow.getDate() + 1);
            return tomorrow.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, { weekday:'long', month:'long', day:'numeric' });
        },
});
})(window, jQuery);
