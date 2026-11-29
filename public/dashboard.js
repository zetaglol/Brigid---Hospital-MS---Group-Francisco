function renderDashboard() {
    const dateLabel = new Intl.DateTimeFormat('en', {
        weekday: 'long', month: 'long', day: 'numeric', year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(today));

    const appointments = data.appointments
        .filter(appointment => appointment.date === today && !['Cancelled','No show'].includes(appointment.status))
        .sort((first, second) => first.time.localeCompare(second.time));
    const checkedIn = appointments.filter(appointment => appointment.status === 'Checked in').length;
    const doctorsOnDuty = data.doctors.filter(doctor => doctor.status === 'On duty').length;
    const unpaidInvoices = data.billing.filter(invoice => invoice.status === 'Unpaid').length;

    const metrics = role === 'Admin' ? [
        { label: 'Appointments today', value: data.summary.appointments_today, icon: 'calendar', page: 'appointments' },
        { label: 'Unpaid invoices', value: data.summary.unpaid_invoices, icon: 'clipboard' },
        { label: 'Low-stock medicines', value: data.summary.low_stock_medicines, icon: 'pill' },
        { label: 'Active alerts', value: data.summary.active_alerts, icon: 'bell', page: 'reports' },
    ] : [
        { label: 'Appointments today', value: appointments.length, detail: `${checkedIn} checked in`, icon: 'calendar', page: 'appointments', color: 'bg-red-50 text-red-800' },
        { label: 'Registered patients', value: data.patients.length, detail: 'View patient directory', icon: 'users', page: 'patients', color: 'bg-orange-50 text-orange-800' },
        { label: 'Doctors on duty', value: doctorsOnDuty, detail: `Of ${data.doctors.length} registered doctors`, icon: 'activity', page: 'doctors', color: 'bg-sky-50 text-sky-800' },
        { label: 'Open invoices', value: unpaidInvoices, detail: 'Awaiting payment', icon: 'clipboard', page: 'billing', color: 'bg-violet-50 text-violet-800' },
    ];

    const actions = [
        { label: 'New appointment', detail: 'Schedule a patient visit', icon: 'calendar', target: 'data-action="new-appointment"' },
        { label: 'Patient records', detail: 'Find a registered patient', icon: 'users', target: 'data-page="patients"' },
        { label: 'Pharmacy', detail: 'Review medicine inventory', icon: 'pill', target: 'data-page="pharmacy"' },
        { label: 'Billing', detail: 'Review invoices and payments', icon: 'clipboard', target: 'data-page="billing"' },
        { label: 'Staff workspace', detail: 'Review shifts and assignments', icon: 'clock', target: 'data-page="staff"' },
        { label: 'Reports & Alerts', detail: 'Review and acknowledge hospital alerts', icon: 'bell', target: 'data-page="reports"' },
    ];

    return `
        <section class="relative isolate overflow-hidden rounded-3xl border border-[#6B0000] bg-[#6B0000] px-6 py-8 text-[#FFF9D4] sm:px-9 sm:py-10">
            <div aria-hidden="true" class="pointer-events-none absolute inset-0 -z-10 bg-gradient-to-br from-[#6B0000] to-[#a30000]"></div>
            <div aria-hidden="true" class="pointer-events-none absolute -right-14 -top-48 -z-10 h-[29rem] w-[29rem] rounded-full border border-[#FFF9D4]/20 shadow-[0_0_0_26px_#fff9d415,0_0_0_52px_#fff9d40a]"></div>
            <div class="flex flex-wrap items-end justify-between gap-6">
                <div>
                    <p class="mb-3 flex items-center gap-2 text-sm font-medium text-[#FFF9D4]/85">${icon('calendar')} ${dateLabel}</p>
                    <h1 class="text-3xl font-semibold tracking-tight sm:text-4xl">Hospital overview</h1>
                    <p class="mt-3 max-w-lg text-base text-[#FFF9D4]/85">Track today's visits, physician availability, and billing activity.</p>
                </div>
                ${canBook() ? `<button type="button" data-action="new-appointment" class="inline-flex items-center gap-2 rounded-xl bg-[#FFF9D4] px-4 py-3 text-sm font-semibold text-[#6B0000] transition hover:bg-white">${icon('plus')} New appointment</button>` : ''}
            </div>
        </section>

        <section aria-label="Hospital activity" class="my-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
            ${metrics.filter(metric => !metric.page || canOpen(metric.page)).map(metric => `
                <${metric.page ? 'button type="button" data-page="'+metric.page+'"' : 'div'} class="panel group min-w-0 p-5 text-left">
                    <span class="grid h-10 w-10 place-items-center rounded-xl ${metric.color || 'bg-red-50 text-red-800'}">${icon(metric.icon)}</span>
                    <span class="muted mt-4 block text-sm font-medium">${metric.label}</span>
                    <span class="ink mt-1 block text-3xl font-semibold tracking-tight">${metric.value}</span>
                    ${metric.detail ? `<span class="muted mt-2 block text-sm">${metric.detail}</span>` : ''}
                </${metric.page ? 'button' : 'div'}>
            `).join('')}
        </section>

        <div class="grid gap-5 xl:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
            ${canOpen('appointments') ? `<section class="panel min-w-0 overflow-hidden" aria-labelledby="today-schedule">
                <div class="flex flex-wrap items-start justify-between gap-3 px-5 py-5 sm:px-6">
                    <div>
                        <h2 id="today-schedule" class="ink text-xl font-semibold tracking-tight">Today's schedule</h2>
                        <p class="muted mt-1 text-sm">Patient appointments across departments</p>
                    </div>
                    <button type="button" data-page="appointments" class="rounded-lg border border-[#887600]/30 px-3 py-2 text-sm font-semibold transition hover:border-[#BF0000]">View schedule</button>
                </div>
                <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Appointment table">
                    <table class="w-full whitespace-nowrap text-left text-sm">
                        <thead class="muted bg-[#887600]/[0.06]">
                            <tr><th scope="col" class="px-5 py-3 font-medium sm:pl-6">Patient</th><th scope="col" class="px-3 py-3 font-medium">Time</th><th scope="col" class="px-3 py-3 font-medium">Doctor</th><th scope="col" class="px-5 py-3 font-medium sm:pr-6">Status</th></tr>
                        </thead>
                        <tbody class="divide-y divide-[#887600]/15">
                            ${appointments.slice(0, 5).map(appointment => `
                                <tr>
                                    <th scope="row" class="px-5 py-4 font-semibold sm:pl-6">
                                        <span class="flex items-center gap-3">
                                            <span aria-hidden="true" class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-red-50 text-xs text-[#6B0000]">${esc(appointment.patient.trim().split(/\s+/).slice(0, 2).map(word => word.charAt(0)).join('').toUpperCase())}</span>
                                            ${esc(appointment.patient)}
                                        </span>
                                    </th>
                                    <td class="muted px-3 py-4">${esc(appointment.time)}</td>
                                    <td class="muted px-3 py-4"><span class="ink block font-medium">${esc(appointment.doctor)}</span>${esc(appointment.department)}</td>
                                    <td class="px-5 py-4 sm:pr-6">${badge(appointment.status)}</td>
                                </tr>
                            `).join('') || '<tr><td colspan="4" class="muted px-5 py-6">No appointments scheduled for today.</td></tr>'}
                        </tbody>
                    </table>
                </div>
            </section>` : ''}

            <section class="panel p-5 sm:p-6" aria-labelledby="quick-actions">
                <h2 id="quick-actions" class="ink text-xl font-semibold tracking-tight">Quick actions</h2>
                <div class="mt-4 grid gap-2 sm:grid-cols-2 xl:grid-cols-1">
                    ${actions.filter(action => action.target.includes('new-appointment') ? canBook() : canOpen(action.target.split('"')[1])).map(action => `
                        <button type="button" ${action.target} class="group flex items-center gap-3 rounded-xl border border-[#887600]/20 p-3 text-left transition hover:border-[#BF0000]">
                            <span class="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-red-50 text-[#6B0000]">${icon(action.icon)}</span>
                            <span class="min-w-0"><span class="ink block text-sm font-semibold">${action.label}</span><span class="muted mt-0.5 block text-sm">${action.detail}</span></span>
                        </button>
                    `).join('')}
                </div>
            </section>
        </div>
    `;
}
