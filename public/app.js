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
 query = '';
 filter = '';
}

async function enter(account) {
 const workspace = await api('/workspace');
 user = account;
 role = roleLabels[account.role];
 data = workspace;
}
const pages = {
 dashboard:['Dashboard','home'],
 patients:['Patients','users','Register patients and review their visit history.','Register patient',[['Patient ID','number'],['Patient','name'],['Date of birth','birth'],['Email','contact'],['Status','status']]],
 appointments:['Appointments','calendar','Book, reschedule, and check in patient visits.','New appointment',[['Visit ID','number'],['Patient','patient'],['Doctor','doctor'],['Date','date'],['Time','time'],['Status','status'],['Calendar','sync']]],
 doctors:['Doctors','activity','Manage physicians, schedules, and consultation records.','Add doctor',[['Doctor','name'],['Department','department'],['Schedule','schedule'],['Availability','status']]],
 staff:['Staff','clock','Manage shifts, assignments, and attendance.','Add staff member',[['Staff member','name'],['Position','position'],['Shift','shift'],['Task','task'],['Task status','taskStatus'],['Attendance','status']]],
 pharmacy:['Pharmacy','pill','Review medicine batches, stock levels, and prescriptions.','Add medicine batch',[['Medicine','name'],['Batch','batch'],['Stock','stock'],['Expiry','expiry'],['Status','status']]],
 billing:['Billing','clipboard','Review visit invoices and record cash payments.',null,[['Invoice','number'],['Patient','patient'],['Total','amount'],['Payment method','method'],['Status','status']]],
 reports:['Reports & Alerts','bell','Review hospital activity and alerts.','Publish alert',[['Alert','title'],['Location','location'],['Priority','priority'],['Status','status']]]
};
const rolePages = {
 Admin:Object.keys(pages),
 'Front Desk Clerk':['dashboard','patients','appointments','reports'],
 Doctor:['dashboard','appointments','patients','doctors','reports'],
 'General Staff':['dashboard','staff','reports'],
 Pharmacist:['dashboard','pharmacy','reports'],
 Cashier:['dashboard','billing','reports']
};
const canOpen = page => (rolePages[role] || []).includes(page);
const canBook = () => role === 'Admin' || role === 'Front Desk Clerk';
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
 const urgent = data.reports.find(row => row.priority === 'Emergency' && row.status === 'Pending');
 app.innerHTML = `<div class="shell">
  <aside class="sidebar" id="sidebar"><a class="brand" href="#dashboard"><img src="assets/brigid.logo.border.redbg.png" alt=""><span><strong>BRIGID</strong><small>Hospital management</small></span></a>
   <nav aria-label="Workspace"><p class="nav-label">Overview</p>${nav('dashboard')}<p class="nav-label mt-4">Hospital operations</p>${Object.keys(pages).slice(1).filter(canOpen).map(nav).join('')}</nav>
   <div class="profile"><span class="avatar">BR</span><div><div class="text-sm font-semibold">${esc(user.full_name)}</div><div class="text-xs">${esc(role)}</div><button data-action="sign-out">Sign out</button></div></div>
  </aside>
  <div class="min-w-0">
   <header class="topbar"><div><button class="btn menu" data-action="menu" aria-label="Toggle navigation" aria-controls="sidebar" aria-expanded="false">${icon('menu')}</button><span class="text-sm font-semibold">${pages[activePage][0]}</span></div>
   <div><span class="muted top-date text-sm">${label}</span><label class="sr-only" for="theme">Appearance</label><select class="btn" id="theme"><option value="system">System</option><option value="light">Light</option><option value="dark">Dark</option></select><button class="btn" data-page="reports" aria-label="Reports and alerts">${icon('bell')}</button></div></header>
   <main id="workspace" class="content" tabindex="-1">${urgent ? `<div class="panel mb-5 flex flex-wrap items-center justify-between gap-3 border-[#bf0000] p-4" role="alert"><span><strong>Emergency alert</strong> &middot; ${esc(urgent.title)} &middot; ${esc(urgent.location)}</span><button class="btn" data-page="reports">View alert</button></div>` : ''}${activePage === 'dashboard' ? renderDashboard() : renderModule(activePage)}</main>
   <footer class="muted text-xs px-6 pb-5 text-right">BRIGID</footer>
  </div></div>`;
 document.querySelector('#theme').value = localStorage.getItem('brigid-theme') || 'system';
}
function canAdd(page) {
 return (['patients','appointments'].includes(page) && canBook()) ||
  (['doctors','staff'].includes(page) && role === 'Admin') || ['pharmacy','reports'].includes(page);
}

function rowActions(page, row) {
 const actions = {
  patients:[['history','History'], ...(canBook() ? [['edit','Edit']] : [])],
  appointments: row.status === 'Scheduled' && canBook()
   ? [['checkin','Check in'],['edit','Reschedule'],['cancel','Cancel']]
   : row.status === 'Checked in' && (role === 'Admin' || role === 'Doctor')
    && data.visits.some(visit => visit.appointmentId === row.id && visit.status === 'Open') ? [['visit','Record visit']] : [],
  doctors:[...(role === 'Admin' ? [['schedule','Edit schedule']] : []),
   ...(role === 'Admin' || row.id === String(user.doctor_id) ? [['duty','Set duty status']] : [])],
  staff:[...(role === 'Admin' ? [['edit','Assign task']] : []),
   ['clock',row.status === 'Clocked in' ? 'Clock out' : 'Clock in'],
   ...(row.taskId && row.taskStatus !== 'Completed' ? [['task','Complete task']] : [])],
  pharmacy:[['edit','Edit stock']],
  billing: row.status === 'Paid' ? [['receipt','Receipt']] : row.status === 'Unpaid' ? [['pay','Record cash payment']] : [],
  reports:row.status === 'Pending' ? [['ack','Acknowledge']] : []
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
 const statusOptions = [...new Set(data[page].map(row => row.status))];
 const totals = page === 'reports' ? [
  ...(canOpen('patients') ? [['Recorded visits',data.visits.length]] : []),
  ...(canOpen('billing') ? [['Paid invoices',data.billing.filter(row => row.status === 'Paid').length]] : []),
  ['Pending alerts',data.reports.filter(row => row.status === 'Pending').length]
 ] : [];
 return `<div class="mb-6 flex flex-wrap items-start justify-between gap-4"><div><h1 class="text-3xl font-semibold tracking-tight">${title}</h1><p class="muted mt-2">${description}</p></div>${canAdd(page) ? `<button class="btn primary" data-action="add">${icon('plus')} ${add}</button>` : ''}</div>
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
const positions = [['nurse','Nurse'],['janitor','Janitor'],['clerk','Clerk']];
const fields = {
 patients:()=>[['firstName','First name'],['lastName','Last name'],
  ['birth','Date of birth','date',true,`max="${today}"`],
  ['sex','Sex',[['female','Female'],['male','Male'],['other','Other']]],
  ['phone','Phone','tel',false],['contact','Email','email',false],
  ['address','Address','text',false],['allergies','Allergy notes','textarea',false],
  ['status','Status',['Active','Archived']]],
 appointments:row=>[
  ['patientId','Patient',choices(data.patients.filter(patient=>patient.status === 'Active' || patient.id === row?.patientId),
   patient=>patient.name + ' (' + patient.number + ')')],
  ['doctorId','Doctor',choices(data.doctors)],
  ['date','Appointment date','date',true,`min="${today}"`],['time','Appointment time','time']],
 doctors:()=>[['name','Doctor name'],['email','Work email','email'],['password','Temporary password','password',true,'minlength="12" autocomplete="new-password"'],
  ['departmentId','Department',departmentChoices(),false],['licenseNo','License number'],['specialty','Specialty'],
  ['fee','Consultation fee (PHP)','number',true,'min="0" max="99999999.99" step="0.01"']],
 staff:row=>row ? [['position','Position',positions],['departmentId','Department',departmentChoices(),false],['task','New task','text',false]] :
  [['name','Staff name'],['email','Work email','email'],['password','Temporary password','password',true,'minlength="12" autocomplete="new-password"'],
   ['position','Position',positions],['departmentId','Department',departmentChoices(),false]],
 pharmacy:row=>[
  ...(row ? [] : [['medicineId','Existing medicine',[['','Register a medicine'],...choices(data.medicines,item=>[item.name,item.strength,item.dosageForm].join(' '))],false],
   ['name','Medicine name','text',false],['dosageForm','Dosage form','text',false],['strength','Strength','text',false],
   ['unitPrice','Unit price (PHP)','number',false,'min="0" step="0.01"'],['reorderLevel','Reorder level','number',false,'min="0" step="1"']]),
  ['batch','Batch number'],['stock','Stock quantity','number',true,'min="0" step="1"'],['expiry','Expiry date','date']],
 reports:()=>[['title','Alert message'],['location','Location','text',false],['priority','Priority',['Notice','Delivery','Emergency']]],
 visit:()=>[['notes','Consultation notes','textarea'],['medicineId','Prescription medicine',
  [['','None'],...choices(data.medicines,item=>[item.name,item.strength,item.dosageForm].join(' '))],false],
  ['quantity','Quantity','number',false,'min="1" step="1"'],['instructions','Prescription instructions','text',false]],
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
 modal.innerHTML = `<div class="mb-5 flex items-center justify-between gap-3"><h2 id="dialog-title" class="text-xl font-semibold">${title}</h2><button type="button" class="btn" data-action="close" aria-label="Close dialog">${icon('close')}</button></div>${body}`;
 modal.setAttribute('aria-labelledby','dialog-title');
 modal.showModal();
}
function openForm(page,row,kind='save') {
 const schema = fields[kind === 'save' ? page : kind](row);
 const titles = {visit:'Record visit',schedule:'Set weekly hours',duty:'Set duty status'};
 const title = titles[kind] || (row ? 'Edit ' + (page === 'appointments' ? 'appointment' : 'record') : pages[page][3]);
 const values = {date:today,duration:30,...row};
 if (page === 'staff') values.task = '';
 if (kind === 'duty') values.status = {'On duty':'on_duty','On leave':'on_leave','Off duty':'off'}[row.status];
 showModal(title,`<form id="record-form" data-kind="${kind}" data-module="${page}" data-id="${esc(row?.id)}" class="grid gap-3">
 ${kind === 'schedule' ? '<p class="muted text-sm">Saving replaces the hours for the selected day.</p>' : ''}
 ${schema.map(([name,label,type,required,extra]) => field(name,label,type,required,extra,values[name])).join('')}
 <p id="form-error" role="alert" class="text-sm" style="color:var(--error)"></p>
 <div class="flex justify-end gap-2"><button type="button" class="btn" data-action="close">Back</button><button class="btn primary">Save</button></div></form>`);
}

async function mutate(path, method, values, message, page) {
 await api(path, method, values);
 if (modal.open) modal.close();
 try {
  data = await api('/workspace');
 } catch (error) {
  if (error.status === 401) throw error;
  notify('Saved. Reload the page to see the latest records.');
  return;
 }
 if (filter && !data[activePage]?.some(row => row.status === filter)) filter = '';
 if (page && page !== activePage) go(page);
 else render();
 notify(message);
}

function confirmAction(title, message, action, id) {
 showModal(title,`<p class="mb-4">${esc(message)}</p>
  <p id="form-error" role="alert" class="mb-3 text-sm" style="color:var(--error)"></p>
  <button class="btn primary" data-action="${action}" data-id="${esc(id)}">Confirm</button>`);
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
 case 'visit': case 'schedule': case 'duty': openForm(activePage,row,action); break;
 case 'checkin': await mutate('/appointments/'+id+'/status','PATCH',{status:'checked_in'},'Patient checked in.'); break;
 case 'cancel': confirmAction('Cancel appointment','Cancel the appointment for '+row.patient+'?','confirm-cancel',id); break;
 case 'confirm-cancel': await mutate('/appointments/'+id+'/status','PATCH',{status:'cancelled'},'Appointment cancelled.'); break;
 case 'clock':
  await mutate('/staff/'+id+'/clock','POST',{action:row.status === 'Clocked in' ? 'out' : 'in'},'Attendance updated.');
  break;
 case 'task': await mutate('/tasks/'+row.taskId+'/complete','POST',undefined,'Task completed.'); break;
 case 'ack': await mutate('/alerts/'+id+'/acknowledgements','POST',undefined,'Alert acknowledged.'); break;
 case 'history': {
  const visits = data.visits.filter(visit => visit.patientId === row.id);
  showModal('Visit history',`<p class="mb-4 font-semibold">${esc(row.name)}</p>${visits.map(visit =>
   `<article class="panel mb-2 p-3"><p class="font-semibold">${esc(visit.date)} &middot; ${esc(visit.doctor)}</p>
    <p>${esc(visit.notes || visit.status)}</p></article>`).join('') || '<p class="muted">No recorded visits.</p>'}`);
  break;
 }
 case 'pay': confirmAction('Record cash payment','Confirm receipt of '+dollars.format(row.amount)+' for '+row.number+'.','confirm-pay',id); break;
 case 'confirm-pay': await mutate('/invoices/'+id+'/payments','POST',undefined,'Cash payment recorded.'); break;
 case 'receipt':
  showModal('Receipt',`<dl class="grid gap-2"><dt>Invoice</dt><dd class="font-semibold">${esc(row.number)}</dd>
   <dt>Patient</dt><dd class="font-semibold">${esc(row.patient)}</dd>
   <dt>Amount paid</dt><dd class="font-semibold">${dollars.format(row.amount)}</dd>
   <dt>Method</dt><dd class="font-semibold">${esc(row.method)}</dd>
   <dt>Paid at</dt><dd class="font-semibold">${esc(row.paidAt)}</dd></dl>
   <button class="btn primary mt-5" data-action="print">Print receipt</button>`);
  break;
 case 'dispense': confirmAction('Dispense prescription','Confirm that you are dispensing this prescription.','confirm-dispense',id); break;
 case 'confirm-dispense': await mutate('/prescriptions/'+id+'/dispense','POST',undefined,'Prescription dispensed.'); break;
 }
}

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
 patients:'/patients', appointments:'/appointments', doctors:'/doctors',
 staff:'/staff', pharmacy:'/medicine-batches', reports:'/alerts'
};
document.addEventListener('submit', event => {
 const form = event.target;
 if (form.id !== 'sign-in' && form.id !== 'record-form') return;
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
 runAction(event.submitter,form.querySelector('#form-error'),async () => {
  if (kind === 'visit') {
   const visit = data.visits.find(item => item.appointmentId === id && item.status === 'Open');
   if (!visit) throw new Error('No open visit was found.');
   return mutate('/visits/'+visit.id,'PATCH',values,'Visit recorded.');
  }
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
