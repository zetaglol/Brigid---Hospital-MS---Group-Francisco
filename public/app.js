const app = document.querySelector('#app');
const modal = document.querySelector('#modal');
const toast = document.querySelector('#toast');
const today = new Intl.DateTimeFormat('sv-SE', {timeZone:'Asia/Manila', year:'numeric', month:'2-digit', day:'2-digit'}).format(new Date());
const dollars = new Intl.NumberFormat('en-PH', {style:'currency', currency:'PHP'});
const roleLabels = {
 admin: 'Admin', front_desk: 'Front Desk Clerk', doctor: 'Doctor',
 general_staff: 'General Staff', pharmacist: 'Pharmacist', cashier: 'Cashier'
};
const icons = {
 home:'M3 11l9-8 9 8v9H3z M9 20v-6h6v6', users:'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2 M22 21v-2a4 4 0 0 0-3-4 M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0z',
 calendar:'M3 5h18v16H3z M7 3v4m10-4v4M3 10h18', activity:'M2 12h5l3-7 4 14 3-7h5', clock:'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0z M12 6v6l4 2',
 pill:'M8 20a5 5 0 0 1-4-8l8-8a5 5 0 0 1 8 6l-8 8a5 5 0 0 1-4 2z M8 8l8 8', clipboard:'M8 5H5v16h14V5h-3 M8 3h8v5H8z M8 12h8m-8 4h8',
 bell:'M5 17h14l-2-4V9a5 5 0 0 0-10 0v4z M10 21h4', plus:'M12 5v14M5 12h14', menu:'M3 6h18M3 12h18M3 18h18', close:'M5 5l14 14M19 5 5 19',
 search:'M16 10a6 6 0 1 1-12 0 6 6 0 0 1 12 0zm-2 4 6 6', check:'m4 12 5 5L20 6', arrow:'M5 12h14m-6-6 6 6-6 6'
};
function icon(name) {
 return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'+(icons[name] || icons.clipboard)+'"/></svg>';
}
const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
function badge(value) {
 const tone = ['Checked in','Completed','On duty','Paid','In stock','Clocked in','Acknowledged','Dispensed'].includes(value) ? 'good' :
 ['Cancelled','Emergency','Out of stock'].includes(value) ? 'danger' : ['Unpaid','Low stock','Pending','Calendar pending'].includes(value) ? 'attention' : '';
 return `<span class="badge ${tone}">${esc(value)}</span>`;
}
let data = {};
let user = null;
let role = '';
let busy = false;
let loading = true;
let activeAlerts = [];
let alertsLoading = false;

async function api(path, method = 'GET', values) {
 const response = await fetch('../api/v1' + path, {
  method,
  credentials: 'same-origin',
  ...(values ? { headers: {'Content-Type':'application/json'}, body:JSON.stringify(values) } : {})
 });
 const payload = await response.json().catch(() => ({}));
 if (!response.ok) {
  const details = payload.error?.details;
  const validation = payload.error?.code === 'VALIDATION_ERROR' && details
   ? Object.entries(details).map(([key,value]) => key + ' — ' + value).join(' ') : '';
  const error = new Error(validation || payload.error?.message || 'Could not reach the BRIGID API.');
  error.status = response.status;
  throw error;
 }
 return payload.data;
}

function clearUser() {
 if (modal.open) modal.close();
 user = null;
 role = '';
 data = {};
 activeAlerts = [];
 query = '';
 filter = '';
}

async function enter(account) {
 const workspace = await api('/workspace');
 if (account.role === 'admin') {
  workspace.users = (await api('/users')).map(accountRow);
  workspace.summary = await api('/dashboard');
 }
 user = account;
 role = roleLabels[account.role];
 data = workspace;
 activeAlerts = [];
 void pollAlerts();
}
const pages = {
 dashboard:['Dashboard','home'],
 users:['Users','users','Manage staff accounts and roles.','Add user',[['Name','full_name'],['Email','email'],['Role','role'],['Status','status']]],
 departments:['Departments','activity','View hospital departments.',null,[['Department','name']]],
 patients:['Patients','users','Register patients and review their visit history.','Register patient',[['Patient ID','number'],['Patient','name'],['Date of birth','birth'],['Email','contact'],['Status','status']]],
 appointments:['Appointments','calendar','Book, reschedule, and check in patient visits.','New appointment',[['Appointment','number'],['Patient','patient'],['Doctor','doctor'],['Date','date'],['Time','time'],['Status','status'],['Calendar','sync']]],
 doctors:['Doctors','activity','Manage physicians, schedules, and consultation records.','Add doctor',[['Doctor','name'],['Department','department'],['Schedule','schedule'],['Availability','status']]],
 staff:['Staff','clock','Manage shifts, assignments, and attendance.',null,[['Staff member','name'],['Position','position'],['Shift','shift'],['Task','task'],['Task status','taskStatus'],['Attendance','status']]],
 pharmacy:['Pharmacy','pill','Review medicine batches, stock levels, and prescriptions.','Record delivery',[['Medicine','name'],['Batch','batch'],['Stock','stock'],['Expiry','expiry'],['Status','status']]],
 billing:['Billing','clipboard','Review invoices and take cash or PayPal payments.',null,[['Invoice','number'],['Patient','patient'],['Total','amount'],['Payment method','method'],['Status','status']]],
 reports:['Reports & Alerts','bell','Review hospital activity and alerts.','Send emergency alert',[['Alert','title'],['Location','location'],['Priority','priority'],['Status','status']]]
};
const rolePages = {
 Admin:['dashboard','users','departments','appointments','doctors','staff','reports'],
 'Front Desk Clerk':['dashboard','patients','appointments','reports'],
 Doctor:['dashboard','appointments','patients','doctors','reports'],
 'General Staff':['dashboard','staff','reports'],
 Pharmacist:['dashboard','pharmacy','reports'],
 Cashier:['dashboard','billing','reports']
};
const canOpen = page => (rolePages[role] || []).includes(page);
const canBook = () => role === 'Front Desk Clerk';
let activePage = 'dashboard';
let query = '';
let filter = '';
let toastTimer;
function notify(message) {
 toast.textContent = message;
 toast.hidden = false;
 clearTimeout(toastTimer);
 toastTimer = setTimeout(() => { toast.hidden = true; }, 3500);
}
function go(page) {
 if (page !== 'dashboard' && !canOpen(page)) return;
 if (location.hash === '#' + page) render();
 else location.hash = page;
}
function nav(page) {
 const [title, symbol] = pages[page];
 return `<a href="#${page}" class="nav-link" ${page === activePage ? 'aria-current="page"' : ''}>${icon(symbol)} ${title}</a>`;
}
function render() {
 const hash = location.hash.slice(1);
 activePage = canOpen(hash) ? hash : 'dashboard';
 if (loading) {
  app.innerHTML = '<main class="login" id="workspace"><p role="status">Loading BRIGID…</p></main>';
  return;
 }
 if (!user) {
  app.innerHTML = `<main class="login" id="workspace" tabindex="-1"><form id="sign-in" class="panel w-full max-w-md p-8">
   <div class="brand !p-0 mb-7"><img src="assets/brigid.logocombo-b.png" alt="Brigid"></div>
   <h1 class="text-2xl font-semibold">Staff workspace</h1>
   <p class="muted my-3">Sign in with your BRIGID staff account.</p>
   ${field('email','Email','email',true,'autocomplete="username"')}
   ${field('password','Password','password',true,'autocomplete="current-password"')}
   <p id="login-error" role="alert" class="mt-3 text-sm" style="color:var(--error)"></p>
   <button class="btn primary mt-5 w-full">Sign in</button>
  </form></main>`;
  return;
 }
 const label = new Intl.DateTimeFormat('en', {month:'short', day:'numeric', year:'numeric', timeZone:'Asia/Manila'}).format(new Date());

 app.innerHTML = `<div class="shell">
  <aside class="sidebar" id="sidebar"><a class="brand" href="#dashboard"><img src="assets/brigid.logo.border.redbg.png" alt=""><span><strong>BRIGID</strong><small>Hospital management</small></span></a>
   <nav aria-label="Workspace"><p class="nav-label">Overview</p>${nav('dashboard')}<p class="nav-label mt-4">Hospital operations</p>${Object.keys(pages).slice(1).filter(canOpen).map(nav).join('')}</nav>
   <div class="profile"><span class="avatar">BR</span><div><div class="text-sm font-semibold">${esc(user.full_name)}</div><div class="text-xs">${esc(role)}</div><button data-action="sign-out">Sign out</button></div></div>
  </aside>
  <div class="min-w-0">
   <header class="topbar"><div><button class="btn menu" data-action="menu" aria-label="Toggle navigation" aria-controls="sidebar" aria-expanded="false">${icon('menu')}</button><span class="text-sm font-semibold">${pages[activePage][0]}</span></div>
   <div><span class="muted top-date text-sm">${label}</span><label class="sr-only" for="theme">Appearance</label><select class="btn" id="theme"><option value="system">System</option><option value="light">Light</option><option value="dark">Dark</option></select><button class="btn" data-page="reports" aria-label="Reports and alerts">${icon('bell')}</button></div></header>
   <main id="workspace" class="content" tabindex="-1"><div id="alert-banner" role="status"></div>${activePage === 'dashboard' ? renderDashboard() : renderModule(activePage)}</main>
   <footer class="muted text-xs px-6 pb-5 text-right">BRIGID</footer>
  </div></div>`;
 document.querySelector('#theme').value = localStorage.getItem('brigid-theme') || 'system';
 renderAlertBanner();
}
function renderAlertBanner() {
 const banner = document.querySelector('#alert-banner');
 if (!banner) return;
 const content = activeAlerts.map(alert => `<div class="panel mb-3 flex flex-wrap items-center justify-between gap-3 p-4">
  <span><strong>${esc(alert.code || 'Delivery notice')}</strong> ${esc(alert.room)} ${esc(alert.message)}</span>
  <button class="btn" data-page="reports">View alerts</button></div>`).join('');
 if (banner.innerHTML !== content) banner.innerHTML = content;
}

async function pollAlerts() {
 if (!user || alertsLoading) return;
 alertsLoading = true;
 const account = user;
 try {
  const alerts = await api('/alerts?status=active');
  if (user !== account) return;
  activeAlerts = alerts;
  const existing = new Map(data.reports.filter(row => row.status === 'Resolved').map(row => [row.id,row]));
  data.reports = alerts.map(alert => ({
   id:String(alert.id), sentBy:String(alert.sent_by), title:alert.code || alert.message,
   priority:alert.alert_type === 'emergency' ? 'Emergency' : 'Delivery', location:alert.room,
   status:alert.acknowledged_at ? 'Acknowledged' : 'Pending', acknowledgements:alert.acknowledgements || []
  })).concat([...existing.values()]);
  renderAlertBanner();
  if (activePage === 'reports' && !modal.open) {
   const rows = document.querySelector('#records-body');
   if (rows) rows.innerHTML = renderRows('reports');
  }
 } catch (error) {
  if (error.status === 401 && user === account) displayError(error);
 } finally {
  alertsLoading = false;
 }
}
setInterval(pollAlerts, 3000);

function canAdd(page) {
 return (['patients','appointments'].includes(page) && canBook()) ||
  (['doctors','users'].includes(page) && role === 'Admin') || ['pharmacy','reports'].includes(page);
}

function rowActions(page, row) {
 const actions = {
  users:[['edit','Edit account']],
  patients:[['history','History'], ...(canBook() ? [['edit','Edit']] : [])],
  appointments:[
   ...(row.status === 'Scheduled' && canBook()
    ? [['checkin','Check in'],['edit','Reschedule'],['cancel','Cancel'],['no-show','Mark no-show']] : []),
   ...(row.status === 'Checked in' && role === 'Doctor'
    && data.visits.some(visit => visit.appointmentId === row.id && visit.status === 'Open') ? [['visit','Record visit']] : []),
   ...(row.sync !== 'Synced' && (canBook() || role === 'Admin') ? [['sync','Retry Calendar sync']] : [])
  ],
  doctors:[...(role === 'Admin' ? [['edit','Edit doctor'],['schedule','Edit schedule']] : []),
   ...(role === 'Admin' || row.id === String(user.doctor_id) ? [['duty','Set duty status']] : [])],
  staff:[...(role === 'Admin' ? [['assign','Assign task']] : [
   ['clock',row.status === 'Clocked in' ? 'Clock out' : 'Clock in'],
   ['tasks','View tasks']]), ['availability','Set availability']],
  pharmacy:[['edit','Correct stock']],
  billing:[['invoice','View invoice'], ...(row.status === 'Paid' ? [['receipt','Receipt']] :
   row.status === 'Unpaid' ? [['charge','Add charge'],['pay','Record cash'],['paypal','PayPal']] : [])],
  reports:[...(row.status === 'Pending' ? [['ack','Acknowledge']] : []),
   ...(row.status !== 'Resolved' && (role === 'Admin' || row.sentBy === String(user.id))
    ? [['acknowledgements','Acknowledgements'],['resolve','Resolve']] : [])]
 };
 return (actions[page] || []).map(([action,label]) =>
  `<button class="btn" data-action="${action}" data-id="${esc(row.id)}">${label}</button>`).join(' ');
}
function renderRows(page) {
 const cols = pages[page][4];
 const rows = data[page].filter(row => (!filter || row.status === filter) && Object.values(row).some(value => String(value).toLowerCase().includes(query.toLowerCase())));
 return rows.map(row => `<tr>${cols.map(([,key]) => `<td>${['status','taskStatus','priority'].includes(key) ? badge(row[key]) : key === 'amount' ? dollars.format(row.amount) : esc(row[key]) || '&mdash;'}</td>`).join('')}<td>${rowActions(page,row)}</td></tr>`).join('') ||
  `<tr><td colspan="${cols.length + 1}" class="muted text-center">No matching records.</td></tr>`;
}
function renderModule(page) {
 const [title,,description,add,cols] = pages[page];
 const statusOptions = [...new Set(data[page].map(row => row.status).filter(Boolean))];
 const totals = page === 'reports' ? [
  ...(canOpen('patients') ? [['Recorded visits',data.visits.length]] : []),
  ...(canOpen('billing') ? [['Paid invoices',data.billing.filter(row => row.status === 'Paid').length]] : []),
  ['Pending alerts',data.reports.filter(row => row.status === 'Pending').length]
 ] : [];
 return `<div class="mb-6 flex flex-wrap items-start justify-between gap-4"><div><h1 class="text-3xl font-semibold tracking-tight">${title}</h1><p class="muted mt-2">${description}</p></div>${canAdd(page) ? `<button class="btn primary" data-action="add">${icon('plus')} ${add}</button>` : ''}
  ${page === 'reports' && ['Admin','Pharmacist'].includes(role) ? '<button class="btn" data-action="delivery">Send delivery notice</button>' : ''}
  ${page === 'reports' && role === 'Admin' ? '<button class="btn" data-action="shift-report">Shift report</button>' : ''}
  ${page === 'doctors' && role === 'Admin' ? '<button class="btn" data-action="workload">Doctor workload</button>' : ''}
  ${page === 'staff' && role === 'Admin' ? '<button class="btn" data-action="roster">Duty roster</button>' : ''}
  ${page === 'pharmacy' ? '<button class="btn" data-action="medicine">Register medicine</button> <button class="btn" data-action="medicine-list">Manage medicines</button> <button class="btn" data-action="expiring">Expiring batches</button>' : ''}</div>
 ${totals.length ? `<div class="mb-5 grid gap-3 sm:grid-cols-3">${totals.map(([label,value]) => `<div class="panel p-5"><p class="muted text-sm">${label}</p><p class="mt-1 text-2xl font-semibold">${value}</p></div>`).join('')}</div>` : ''}
 ${page === 'pharmacy' ? renderPrescriptions() : ''}
 <section class="panel overflow-hidden" aria-label="${title} records"><div class="flex flex-wrap gap-3 p-4">
 <label class="flex min-w-0 items-center gap-2">${icon('search')}<span class="sr-only">Search records</span><input class="field" id="record-search" type="search" placeholder="Search records" value="${esc(query)}"></label>
 <label><span class="sr-only">Filter by status</span><select class="field" id="record-filter"><option value="">All statuses</option>${statusOptions.map(status => `<option ${filter === status ? 'selected' : ''}>${esc(status)}</option>`).join('')}</select></label></div>
 <div class="table-scroll" tabindex="0" role="region" aria-label="${title} table"><table class="records"><thead><tr>${cols.map(([label]) => `<th scope="col">${label}</th>`).join('')}<th scope="col">Actions</th></tr></thead><tbody id="records-body">${renderRows(page)}</tbody></table></div></section>`;
}
function renderPrescriptions() {
 const queue = data.prescriptions.map(item => {
  const items = item.items.map(row => esc(row.medicine) + ' × ' + esc(row.quantity)).join(', ');
  const action = item.dispensed ? badge('Dispensed') :
   `<button class="btn" data-action="dispense" data-id="${esc(item.id)}">Dispense</button>`;
  return `<div class="mb-2 flex flex-wrap items-center gap-3"><span>${esc(item.patient)} &middot; ${items}</span>${action}</div>`;
 }).join('');
 return `<section class="panel mb-5 p-5"><h2 class="mb-3 text-lg font-semibold">Prescription queue</h2>
  ${queue || '<p class="muted text-sm">No prescriptions in the queue.</p>'}</section>`;
}
const choices = (rows, label = row => row.name) => rows.map(row => [row.id,label(row)]);
const departmentChoices = () => [['','Unassigned'], ...choices(data.departments)];
const accountRow = row => ({...row,id:String(row.id), status:Number(row.is_active) ? 'Active' : 'Inactive'});
const positions = [['nurse','Nurse'],['janitor','Janitor'],['clerk','Clerk']];
const fields = {
 users:row=>[['full_name','Full name'],['email','Work email','email'],
  ['role','Role',Object.entries(roleLabels)],
  ['password',row ? 'New password' : 'Temporary password','password',!row,'minlength="8" autocomplete="new-password"'],
  ...(row ? [['is_active','Status',[['1','Active'],['0','Inactive']]]] : []),
   ['department_id','Department',departmentChoices(),false],
   ['position','Position',[['','Select position'],...positions],false],
   ['license_no','Doctor license number','text',false],['specialty','Doctor specialty','text',false],
   ['consultation_fee','Doctor consultation fee','number',false,'min="0" step="0.01"']],
 patients:()=>[['firstName','First name'],['lastName','Last name'],
  ['birth','Date of birth','date',true,`max="${today}"`],
  ['sex','Sex',[['female','Female'],['male','Male'],['other','Other']]],
  ['phone','Phone','tel',false],['contact','Email','email',false],
  ['address','Address','text',false],['allergies','Allergy notes','textarea',false],
  ['status','Status',['Active','Archived']]],
 appointments:row=>[
  ...(row ? [] : [
   ['patient_id','Patient',choices(data.patients.filter(patient=>patient.status === 'Active'),
    patient=>patient.name + ' (' + patient.number + ')')],
   ['department_id','Department',[['','Choose a department'],...choices(data.departments)]],
   ['doctor_id','Doctor',[['','Choose an on-duty doctor']]]]),
  ['date','Appointment date','date',true,`min="${today}"`],
  ['time','Available time',[['','Choose an available time']]]],
 doctors:row=>[['full_name','Doctor name'],...(row ? [] : [
  ['email','Work email','email'],['password','Temporary password','password',true,'minlength="12" autocomplete="new-password"']]),
  ['department_id','Department',departmentChoices(),false],['license_no','License number'],['specialty','Specialty'],
  ['consultation_fee','Consultation fee (PHP)','number',true,'min="0" max="99999999.99" step="0.01"'],
  ['google_calendar_id','Google Calendar ID','text',false]],
 pharmacy:row=>row ? [['change_qty','Stock adjustment','number',true,'step="1"']] : [
  ['medicine_id','Medicine',choices(data.medicines,item=>[item.name,item.strength,item.dosageForm].join(' '))],
  ['batch_no','Batch number'],['change_qty','Delivered quantity','number',true,'min="1" step="1"'],['expiry_date','Expiry date','date']],
 medicine:()=>[['name','Medicine'],['dosage_form','Dosage form'],['strength','Strength'],
  ['unit_price','Unit price (PHP)','number',true,'min="0" step="0.01"'],
  ['reorder_level','Reorder level','number',true,'min="0" step="1"']],
 reports:()=>[['code','Emergency code'],['room','Room'],['patient_id','Patient ID','number',false,'min="1" step="1"'],
  ['message','Message','textarea',false]],
 delivery:()=>[['message','Delivery message','textarea']],
 cancel:()=>[['reason','Cancellation reason','textarea']],
 availability:()=>[['availability','Availability',[['on_duty','On duty'],['on_break','On break'],['on_leave','On leave'],['off','Off duty']]]],
 assign:()=>[['title','Task title'],['location','Location'],['due_at','Due time','datetime-local']],
 task:()=>[['status','Task status',[['pending','Pending'],['in_progress','In progress'],['done','Done']]]],
 charge:()=>[['item_type','Charge type',[['lab','Lab'],['other','Other']]],['description','Description'],
  ['quantity','Quantity','number',true,'min="1" step="1"'],['unit_price','Unit price (PHP)','number',true,'min="0" step="0.01"']],
 'shift-report':()=>[['date','Date','date'],['shift','Shift',['day','evening','night']]],
 roster:()=>[['date','Date','date']],
 workload:()=>[['from','From date','date',false],['to','To date','date',false]],
 visit:()=>[['diagnosis','Diagnosis','textarea'],['notes','Consultation notes','textarea',false]],
 schedule:()=>[['day','Day',[['0','Sunday'],['1','Monday'],['2','Tuesday'],['3','Wednesday'],['4','Thursday'],['5','Friday'],['6','Saturday']]],
  ['start','Start time','time'],['end','End time','time'],['duration','Slot duration (minutes)','number',true,'min="5" max="240"']],
 duty:()=>[['status','Duty status',[['on_duty','On duty'],['on_leave','On leave'],['off','Off duty']]]]
};
function field(name,label,type='text',required=true,extra='',value='') {
 const attrs = `name="${name}" class="field" ${required ? 'required' : ''}`;
 const input = Array.isArray(type) ? `<select ${attrs}>${type.map(option => Array.isArray(option) ? option : [option,option]).map(([option,label]) => `<option value="${esc(option)}" ${option === String(value ?? '') ? 'selected' : ''}>${esc(label)}</option>`).join('')}</select>` :
 type === 'textarea' ? `<textarea ${attrs} rows="3" maxlength="500">${esc(value)}</textarea>` :
 `<input ${attrs} type="${type}" value="${esc(value)}" ${extra}>`;
 return `<label class="field-label">${label}${input}</label>`;
}
function showModal(title,body) {
 const wasOpen = modal.open;
 modal.innerHTML = `<div class="mb-5 flex items-center justify-between gap-3"><h2 id="dialog-title" class="text-xl font-semibold">${title}</h2><button type="button" class="btn" data-action="close" aria-label="Close dialog">${icon('close')}</button></div>${body}`;
 modal.setAttribute('aria-labelledby','dialog-title');
 if (!wasOpen) modal.showModal();
}
function showPrescriptionItem() {
 const container = modal.querySelector('#prescription-items');
 container.insertAdjacentHTML('beforeend', `<div class="panel mb-2 grid gap-2 p-3" data-prescription-item>
  ${field('medicine_id','Medicine',choices(data.medicines,item=>[item.name,item.strength,item.dosageForm].join(' ')))}
  ${field('quantity','Quantity','number',true,'min="1" step="1"',1)}
  ${field('instructions','Instructions','text',false)}
  <button type="button" class="btn" data-action="remove-prescription-item">Remove</button></div>`);
}
async function refreshSlots(form, existingDoctor) {
 const doctorSelect = form.elements.doctor_id;
 const timeSelect = form.elements.time;
 const submit = form.querySelector('[type="submit"], button:not([type])');
 if (doctorSelect) {
  const previous = doctorSelect.value;
  const doctors = data.doctors.filter(doctor => doctor.status === 'On duty' && doctor.departmentId === form.elements.department_id.value);
  doctorSelect.replaceChildren(new Option('Choose an on-duty doctor',''),...doctors.map(doctor=>new Option(doctor.name,doctor.id)));
  doctorSelect.value = doctors.some(doctor=>doctor.id === previous) ? previous : '';
 }
 const doctor = doctorSelect?.value || existingDoctor;
 const date = form.elements.date.value;
 const key = doctor + ':' + date;
 form.dataset.slotsKey = key;
 timeSelect.replaceChildren(new Option('Choose an available time',''));
 submit.disabled = true;
 if (!doctor || !date) return;
 try {
  const slots = await api('/doctors/'+doctor+'/slots?date='+encodeURIComponent(date));
  if (!form.isConnected || form.dataset.slotsKey !== key) return;
  for (const slot of slots) {
   const time = slot.start_at.slice(11,16);
   timeSelect.add(new Option(time,time));
  }
  const error = form.querySelector('#form-error');
  error.textContent = slots.length ? '' : 'No available times on this date.';
  submit.disabled = !slots.length;
 } catch (error) {
  if (form.isConnected && form.dataset.slotsKey === key) displayError(error,form.querySelector('#form-error'));
 }
}
function openForm(page,row,kind='save') {
 const schema = fields[kind === 'save' ? page : kind](row);
 const titles = {visit:'Record visit',schedule:'Set weekly hours',duty:'Set duty status',cancel:'Cancel appointment',
  availability:'Set availability',assign:'Assign task',task:'Update task',charge:'Add invoice charge',
  medicine:'Register medicine',delivery:'Send delivery notice','shift-report':'Shift report',roster:'Duty roster',workload:'Doctor workload'};
 const title = kind === 'medicine' && row ? 'Edit medicine' : titles[kind] || (row ? 'Edit ' + (page === 'appointments' ? 'appointment' : 'record') : pages[page][3]);
 const values = {date:today,duration:30,quantity:1,reorder_level:0,...row};
 if (page === 'doctors' && row) Object.assign(values,{full_name:row.name,department_id:row.departmentId,
  license_no:row.licenseNo,consultation_fee:row.fee,google_calendar_id:row.calendarId});
 if (kind === 'task') values.status = {'Completed':'done','In progress':'in_progress','Pending':'pending'}[row.taskStatus];

 if (kind === 'duty') values.status = {'On duty':'on_duty','On leave':'on_leave','Off duty':'off'}[row.status];
 showModal(title,`<form id="record-form" data-kind="${kind}" data-module="${page}" data-id="${esc(row?.id)}" class="grid gap-3">
 ${kind === 'schedule' ? '<p class="muted text-sm">Saving replaces the hours for the selected day.</p>' : ''}
 ${schema.map(([name,label,type,required,extra]) => field(name,label,type,required,extra,values[name])).join('')}
 ${kind === 'delivery' ? `<label class="field-label">Departments<select class="field" name="department_ids" multiple required>
  ${data.departments.map(dep=>`<option value="${esc(dep.id)}">${esc(dep.name)}</option>`).join('')}</select></label>` : ''}
 ${kind === 'visit' ? `<fieldset><legend>Prescription medicines</legend><div id="prescription-items"></div>
  <button type="button" class="btn" data-action="add-prescription-item">Add medicine</button></fieldset>` : ''}
 <p id="form-error" role="alert" class="text-sm" style="color:var(--error)"></p>
 <div class="flex justify-end gap-2"><button type="button" class="btn" data-action="close">Back</button><button class="btn primary">Save</button></div></form>`);
 if (page === 'appointments' && kind === 'save') void refreshSlots(modal.querySelector('form'), row?.doctorId);
}

async function mutate(path, method, values, message, page) {
 const result = await api(path, method, values);
 if (modal.open) modal.close();
 try {
  const workspace = await api('/workspace');
  if (role === 'Admin') {
   workspace.users = (await api('/users')).map(accountRow);
   workspace.summary = await api('/dashboard');
  }
  data = workspace;
  void pollAlerts();
 } catch (error) {
  if (error.status === 401) throw error;
  notify('Saved. Reload the page to see the latest records.');
  return;
 }
 if (filter && !data[activePage]?.some(row => row.status === filter)) filter = '';
 if (page && page !== activePage) go(page);
 else render();
 notify(typeof message === 'function' ? message(result) : message);
}

function confirmAction(title, message, action, id) {
 showModal(title,`<p class="mb-4">${esc(message)}</p>
  <p id="form-error" role="alert" class="mb-3 text-sm" style="color:var(--error)"></p>
  <button class="btn primary" data-action="${action}" data-id="${esc(id)}">Confirm</button>`);
}

function listRecords(rows, format) {
 return rows.length ? `<ul class="my-2">${rows.map(row=>`<li class="panel mb-2 p-3">${esc(format(row))}</li>`).join('')}</ul>` :
  '<p class="muted my-2">No records.</p>';
}
async function renderReport(kind, values) {
 const params = new URLSearchParams(Object.entries(values).filter(([,value])=>value));
 if (kind === 'workload') {
  const counts = await api('/reports/doctor-workload?'+params);
  showModal('Doctor workload',listRecords(counts,row=>row.full_name+' · '+row.patients_today+' today · '+row.patients_in_range+' in range'));
  return;
 }
 if (kind === 'roster') {
  const roster = await api('/staff?'+params);
  showModal('Duty roster · '+esc(values.date),Object.entries(roster).map(([position,rows])=>`
   <h3 class="font-semibold">${esc(position)}</h3>
   ${listRecords(rows,row=>[row.full_name,row.department,row.clock_in,row.clock_out].filter(Boolean).join(' · '))}`).join(''));
  return;
 }
 const report = await api('/reports/shift?'+params);
 showModal('Shift report · '+esc(values.date),`<p>${esc(report.start_at)} to ${esc(report.end_at)}</p>
  <h3 class="font-semibold">Staff on duty</h3>${listRecords(report.staff_on_duty,row=>row.full_name+' · '+row.position)}
  <h3 class="font-semibold">Tasks done</h3>${listRecords(report.tasks_done,row=>row.title+' · '+row.completed_at)}
  <h3 class="font-semibold">Alerts</h3>${listRecords(report.alerts,row=>(row.code || row.message)+' · '+row.created_at)}`);
}
async function handleAction(action,id,button) {
 const row = data[activePage]?.find(record => record.id === id);
 switch(action) {
 case 'menu': button.setAttribute('aria-expanded',String(document.querySelector('#sidebar').classList.toggle('open'))); break;
 case 'close': modal.close(); break;
 case 'print': window.print(); break;
 case 'sign-out':
  await api('/auth/logout','POST');
  clearUser();
  go('dashboard');
  render();
  break;
 case 'new-appointment': if (canBook()) openForm('appointments'); break;
 case 'add': if (canAdd(activePage)) openForm(activePage); break;
 case 'edit': openForm(activePage,row); break;
 case 'assign': case 'availability': case 'charge':
  openForm(activePage,row,action); break;
 case 'delivery': case 'medicine': case 'shift-report': case 'roster': case 'workload':
  openForm(activePage,null,action); break;
 case 'tasks': {
  const tasks = await api('/tasks?assigned_to=me');
  showModal('My tasks', tasks.map(task=>`<article class="panel mb-2 p-3">
   <h3 class="font-semibold">${esc(task.title)}</h3><p>${esc(task.location)} · ${esc(task.due_at)}</p>
   <form data-module="staff" data-kind="task" data-id="${esc(task.id)}" class="grid gap-2">
   ${field('status','Status',fields.task()[0][2],true,'',task.status)}
   <p data-form-error role="alert"></p><button class="btn">Save task</button></form></article>`).join('') ||
   '<p>No assigned tasks.</p>');
  break;
 }
 case 'medicine-list': {
  const medicines = await api('/medicines');
  showModal('Medicines', medicines.map(item=>`<article class="panel mb-2 p-3">
   <h3 class="font-semibold">${esc(item.name)} · ${esc(item.strength)}</h3>
   <p>${esc(item.stock)} in stock${Number(item.stock) < Number(item.reorder_level) ? ' · Low stock' : ''}</p>
   <button type="button" class="btn" data-action="edit-medicine" data-id="${esc(item.id)}">Edit medicine</button></article>`).join('') ||
   '<p>No registered medicines.</p>');
  break;
 }
 case 'edit-medicine': {
  const medicines = await api('/medicines');
  const medicine = medicines.find(item=>String(item.id) === id);
  if (medicine) openForm('pharmacy',medicine,'medicine');
  break;
 }
 case 'expiring': {
  const batches = await api('/medicine-batches?expiring_within=30');
  showModal('Batches expiring within 30 days',listRecords(batches,
   batch=>[batch.medicine,batch.batch_no,batch.expiry_date,batch.qty_on_hand+' in stock'].join(' · ')));
  break;
 }
 case 'add-prescription-item': showPrescriptionItem(); break;
 case 'remove-prescription-item': button.closest('[data-prescription-item]').remove(); break;
 case 'visit': case 'schedule': case 'duty': openForm(activePage,row,action); break;
 case 'checkin': await mutate('/visits','POST',{appointment_id:id},'Patient checked in.'); break;
 case 'cancel': openForm('appointments',row,'cancel'); break;
 case 'no-show': confirmAction('Mark no-show','Mark this appointment as a no-show?','confirm-no-show',id); break;
 case 'confirm-no-show': await mutate('/appointments/'+id+'/status','PATCH',{status:'no_show'},'Appointment marked as a no-show.'); break;
 case 'sync': await mutate('/appointments/'+id+'/calendar-syncs','POST',undefined,'Calendar status refreshed.'); break;
 case 'clock':
  if (row.status === 'Clocked in') await mutate('/shifts/'+row.shiftId,'PATCH',undefined,'Clocked out.');
  else await mutate('/shifts','POST',undefined,'Clocked in.');
  break;
 case 'ack': await mutate('/alerts/'+id+'/acknowledgements','POST',undefined,'Alert acknowledged.'); break;
 case 'resolve': await mutate('/alerts/'+id,'PATCH',{status:'resolved'},'Alert resolved.'); break;
 case 'acknowledgements':
  showModal('Acknowledgements', listRecords(row.acknowledgements || [], entry => entry.full_name + ' · ' + entry.acknowledged_at));
  break;
 case 'history': {
  const history = await api('/patients/'+id+'/history');
  showModal('Patient history',`<p class="mb-4 font-semibold">${esc(row.name)}</p>
   <h3 class="font-semibold">Visits</h3>${listRecords(history.visits, visit => [visit.started_at,visit.diagnosis,visit.notes].filter(Boolean).join(' · '))}
   <h3 class="font-semibold">Prescriptions</h3>${listRecords(history.prescriptions, item => [item.medicine+' × '+item.quantity,item.instructions,item.status].filter(Boolean).join(' · '))}
   <h3 class="font-semibold">Payments</h3>${listRecords(history.payments, payment => [payment.invoice_no,payment.method,dollars.format(payment.amount),payment.created_at].join(' · '))}`);
  break;
 }
 case 'pay': confirmAction('Record cash payment','Confirm receipt of '+dollars.format(row.amount)+' for '+row.number+'.','confirm-pay',id); break;
 case 'confirm-pay': await mutate('/invoices/'+id+'/payments','POST',undefined,
  result => result.payment_method === 'paypal' ? 'Previous PayPal payment confirmed. No cash payment recorded.' : 'Cash payment recorded.'); break;
 case 'invoice': case 'receipt': {
  const invoice = await api('/invoices/'+id+(action === 'receipt' ? '/receipt' : ''));
  const payment = invoice.payment;
  showModal(action === 'receipt' ? 'Receipt' : 'Invoice detail',`<dl class="grid gap-2">
   <dt>Invoice</dt><dd class="font-semibold">${esc(invoice.invoice_no)}</dd>
   <dt>Patient</dt><dd>${esc(invoice.patient)}</dd>
   <dt>Status</dt><dd>${esc(invoice.status)}</dd>
   <dt>Total</dt><dd>${dollars.format(invoice.total_amount)}</dd>
   ${payment ? `<dt>Payment</dt><dd>${esc(payment.method)} ${esc(payment.payer_masked)} · ${esc(invoice.paid_at)}</dd>` : ''}</dl>
   <h3 class="mt-4 font-semibold">Charges</h3>
   ${listRecords(invoice.items,item => item.description+' × '+item.quantity+' · '+dollars.format(item.line_total))}
   ${payment ? '<button class="btn primary mt-5" data-action="print">Print receipt</button>' : ''}`);
  break;
 }
 case 'paypal': {
  const order = await api('/invoices/'+id+'/paypal-orders','POST');
  const url = order.approve_url ? new URL(order.approve_url) : null;
  // only open real PayPal pages, sandbox now or live later
  if (url && (url.protocol !== 'https:' || !['www.sandbox.paypal.com','www.paypal.com'].includes(url.hostname))) {
   throw new Error('PayPal returned an invalid checkout address.');
  }
  showModal('Pay with PayPal',`<p class="mb-3">${esc(row.number)} · ${dollars.format(order.amount)}</p>
   ${url && order.status !== 'APPROVED' && order.status !== 'COMPLETED'
    ? `<a class="btn mb-3" href="${esc(url.href)}" target="_blank" rel="noopener noreferrer">Open PayPal checkout</a>` : ''}
   <p class="mb-3">The patient logs in to PayPal and pays with their balance or card. Once they approve, BRIGID records the payment on its own. If it doesnt, select Capture payment.</p>
   <p id="form-error" role="alert" class="mb-3 text-sm" style="color:var(--error)"></p>
   <button class="btn primary" data-action="capture-paypal" data-id="${esc(order.order_id)}">Capture payment</button>`);
  break;
 }
 case 'capture-paypal': await mutate('/paypal-orders/'+encodeURIComponent(id)+'/captures','POST',undefined,'PayPal payment recorded.'); break;
 case 'dispense': confirmAction('Dispense prescription','Confirm that you are dispensing this prescription.','confirm-dispense',id); break;
 case 'confirm-dispense': await mutate('/prescriptions/'+id+'/status','PATCH',{status:'dispensed'},'Prescription dispensed.'); break;
 }
}

// paypal-return.html tells this tab the order was approved, so capture it without another click
if ('BroadcastChannel' in window) new BroadcastChannel('brigid-paypal').onmessage = event => {
 const button = document.querySelector('[data-action="capture-paypal"]');
 if (modal.open && button && button.dataset.id === event.data?.orderId) button.click();
};

function displayError(error, target) {
 if (error.status === 401 && user) {
  clearUser();
  render();
  document.querySelector('#login-error').textContent = 'Your session ended. Sign in again.';
 } else if (target?.isConnected) target.textContent = error.message;
 else notify(error.message);
}

async function runAction(control, target, action) {
 if (busy) return;
 busy = true;
 if (control) control.disabled = true;
 if (target) target.textContent = '';
 try {
  await action();
 } catch (error) {
  displayError(error,target);
 } finally {
  busy = false;
  if (control) control.disabled = false;
 }
}

document.addEventListener('click', event => {
 const control = event.target.closest('[data-action],[data-page]');
 if (!control) {
  const sidebar = document.querySelector('.sidebar.open');
  if (sidebar && !sidebar.contains(event.target)) document.querySelector('[data-action="menu"]').click();
  return;
 }
 if (control.dataset.page) go(control.dataset.page);
 else runAction(control,document.querySelector('#form-error'),() =>
  handleAction(control.dataset.action,control.dataset.id,control));
});

const endpoints = {
 patients:'/patients', appointments:'/appointments', doctors:'/doctors', users:'/users'
};
document.addEventListener('submit', event => {
 const form = event.target;
 if (form.id !== 'sign-in' && form.id !== 'record-form' && form.dataset.kind !== 'task') return;
 event.preventDefault();
 const values = Object.fromEntries(new FormData(form));
 if (form.id === 'sign-in') {
  runAction(event.submitter,form.querySelector('#login-error'),async () => {
   const result = await api('/auth/login','POST',values);
   await enter(result.user);
   render();
  });
  return;
 }
 const {module:page,kind,id} = form.dataset;
 const record = data[page]?.find(row => row.id === id);
 runAction(event.submitter,form.querySelector('#form-error,[data-form-error]'),async () => {
  if (kind === 'visit') {
   const visit = data.visits.find(item => item.appointmentId === id && item.status === 'Open');
   if (!visit) throw new Error('No open visit was found.');
   if (!form.dataset.prescriptionSaved) {
    const items = [...form.querySelectorAll('[data-prescription-item]')].map(item => Object.fromEntries(
     [...item.querySelectorAll('input,select')].map(control=>[control.name,control.value])));
    if (items.length) {
     await api('/visits/'+visit.id+'/prescriptions','POST',{items});
     form.dataset.prescriptionSaved = '1';
     form.querySelector('fieldset').disabled = true;
    }
   }
   return mutate('/visits/'+visit.id,'PATCH',{diagnosis:values.diagnosis,notes:values.notes,status:'closed'},'Visit closed.');
  }
  if (kind === 'cancel') return mutate('/appointments/'+id+'/status','PATCH',{status:'cancelled',reason:values.reason},'Appointment cancelled.');
  if (kind === 'availability') return mutate('/staff/'+id+'/availability','PATCH',values,'Availability updated.');
  if (kind === 'assign') return mutate('/tasks','POST',{...values,assigned_to:id},'Task assigned.');
  if (kind === 'task') return mutate('/tasks/'+id+'/status','PATCH',values,'Task updated.');
  if (kind === 'charge') return mutate('/invoices/'+id+'/items','POST',values,'Charge added.');
  if (kind === 'medicine') return mutate('/medicines'+(id ? '/'+id : ''),id ? 'PATCH' : 'POST',values,'Medicine saved.');
  if (kind === 'delivery') return mutate('/alerts','POST',{alert_type:'delivery',message:values.message,
   department_ids:new FormData(form).getAll('department_ids')},'Delivery notice sent.');
  if (['shift-report','roster','workload'].includes(kind)) return renderReport(kind,values);
  if (page === 'reports') return mutate('/alerts','POST',{...values,alert_type:'emergency'},'Emergency alert sent.');
  if (page === 'pharmacy') return mutate('/medicines/'+(record?.medicineId || values.medicine_id)+'/stock-movements','POST',
   {...values,reason:id ? 'correction' : 'delivery',batch_id:id || undefined},'Stock updated.');
  if (page === 'users' && id && !values.password) delete values.password;
  if (kind === 'schedule') return mutate('/doctors/'+id+'/schedule','PUT',values,'Schedule saved.');
  if (kind === 'duty') return mutate('/doctors/'+id+'/duty-status','PATCH',values,'Duty status updated.');
  return mutate(endpoints[page]+(id ? '/'+id : ''),id ? 'PATCH' : 'POST',values,
   page === 'reports' ? 'Alert published.' : 'Record saved.',page);
 });
});
document.addEventListener('input', event => {
 if (event.target.id !== 'record-search') return;
 query = event.target.value;
 document.querySelector('#records-body').innerHTML = renderRows(activePage);
});
document.addEventListener('change', event => {
 const form = event.target.form;
 if (form?.dataset.module === 'appointments' && form.dataset.kind === 'save' &&
  ['date','doctor_id','department_id'].includes(event.target.name)) {
  const row = data.appointments.find(item=>item.id === form.dataset.id);
  void refreshSlots(form,row?.doctorId);
 }
 if (event.target.id === 'record-filter') {
  filter = event.target.value;
  document.querySelector('#records-body').innerHTML = renderRows(activePage);
 }
 if (event.target.id === 'theme') {
  localStorage.setItem('brigid-theme',event.target.value);
  applyTheme();
 }
});
const prefersDark = matchMedia('(prefers-color-scheme: dark)');
function applyTheme() {
 const theme = localStorage.getItem('brigid-theme') || 'system';
 document.documentElement.dataset.theme = theme === 'dark' || (theme === 'system' && prefersDark.matches) ? 'dark' : 'light';
}
prefersDark.addEventListener('change',applyTheme);
window.addEventListener('hashchange', () => {
 query = '';
 filter = '';
 render();
 document.querySelector('#workspace')?.focus();
});
document.addEventListener('keydown', event => {
 if (event.key === 'Escape' && document.querySelector('.sidebar.open') && !modal.open) {
  const menu = document.querySelector('[data-action="menu"]');
  menu.click();
  menu.focus();
 }
});
applyTheme();
render();
(async () => {
 let error;
 try {
  const result = await api('/auth/me');
  await enter(result.user);
 } catch (failure) {
  if (failure.status !== 401) error = failure;
 } finally {
  loading = false;
  render();
  if (error) displayError(error,document.querySelector('#login-error'));
 }
})();
