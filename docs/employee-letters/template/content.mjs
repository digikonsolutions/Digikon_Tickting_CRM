// Wording and fields for the two employee documents.
//
// This file is the single source of the text: build.mjs turns it into both the PDF and the Word file,
// so the two can never say different things.
//
// DRAFT WORDING. It has not been reviewed by a lawyer or HR professional and must not be used for a
// real employee until it has. Employee and salary values are fictitious sample data.
//
// Inline syntax:  {{field.name}} is filled from COMPANY, SAMPLE or PENDING, **text** is bold.

// Real company details. Name and website: https://digikonsolution.com (read 28 November 2026).
// Location: given by the company (Hajipura, Sialkot). Governing law and courts are drafted from that
// location and still need the legal reviewer's confirmation.
export const COMPANY = {
  'company.trading_name': 'DigiKon Solutions',
  'company.address': 'Hajipura, Sialkot, Punjab, Pakistan',
  'company.website': 'digikonsolution.com',
  'company.governing_law': 'the laws of Pakistan as they apply in Punjab',
  'company.courts': 'Sialkot',
}

// Company facts nobody has confirmed yet. They print highlighted so they cannot be missed.
export const PENDING = {
  'company.legal_name': '[Registered legal name]',
  'company.registration_no': '[Registration no.]',
  'company.phone': '[Office phone]',
  'company.email': '[HR email address]',
  'signatory.name': '[Authorised signatory name]',
  'signatory.title': '[Signatory designation]',
}

// Obviously fictitious. Never replace these with a real person's details in this folder.
export const SAMPLE = {
  'letter.reference': 'DKS/HR/SAMPLE/0001',
  'contract.reference': 'DKS/EC/SAMPLE/0001',
  'letter.issue_date': '1 January 2030',
  'letter.accept_by': '8 January 2030',
  'employee.title_name': 'Mr./Ms. Sample Employee',
  'employee.full_name': 'Sample Employee',
  'employee.first_name': 'Sample',
  'employee.father_name': 'Sample Parent',
  'employee.cnic': '00000-0000000-0',
  'employee.code': 'EMP-0000',
  'employee.address': 'House 0, Example Street, Sample Town',
  'employee.city': 'Sample City',
  'employee.email': 'sample.employee@example.com',
  'job.designation': 'Software Developer',
  'job.department': 'Software',
  'job.employment_type': 'Full time',
  'job.start_date': '15 January 2030',
  'job.probation_months': '3 months',
  'job.probation_end_date': '14 April 2030',
  'job.reports_to': 'Sample Manager, Team Lead',
  'job.location': 'Company office, Hajipura, Sialkot',
  'job.working_hours': '10:00 to 17:00 including a one-hour break, Monday to Saturday',
  'job.weekly_hours': '36',
  'terms.notice_probation': 'seven (7) days',
  'terms.notice_confirmed': 'thirty (30) days',
  // Leave and probation figures: summaries of the Punjab Labour Code 2026 (see PLAN.md). To be confirmed.
  'terms.annual_leave': '18',
  'terms.casual_leave': '10',
  'terms.sick_leave': '8',
  'terms.non_solicit_months': 'twelve (12) months',
  'pay.salary': 'PKR 100,000',
  'pay.salary_words': 'Pakistani Rupees one hundred thousand only',
  'pay.method': 'bank transfer',
  'pay.pay_day': 'on or before the 5th day of the following month',
}

const payTable = { type: 'pay', label: 'Monthly salary', amount: '{{pay.salary}}' }

export const DOCUMENTS = [
  {
    key: 'appointment-letter',
    name: 'Appointment Letter',
    reference: '{{letter.reference}}',
    initials: false,
    blocks: [
      { type: 'meta', rows: [['Reference', '{{letter.reference}}'], ['Date', '{{letter.issue_date}}']] },
      {
        type: 'address',
        lines: [
          '**{{employee.title_name}}**',
          'Father’s name: {{employee.father_name}}',
          'CNIC: {{employee.cnic}}',
          '{{employee.address}}, {{employee.city}}',
        ],
      },
      { type: 'title', text: 'Letter of Appointment', sub: '{{job.designation}} · {{job.department}} department' },
      { type: 'p', text: 'Dear {{employee.first_name}},' },
      { type: 'p', text: 'We are pleased to appoint you as **{{job.designation}}** at {{company.trading_name}} (the “Company”). We were impressed by what you can bring to the team and look forward to working with you. The main terms of your appointment are set out below.' },
      { type: 'h', text: 'Your appointment' },
      {
        type: 'terms',
        rows: [
          ['Position', '{{job.designation}}'],
          ['Employee code', '{{employee.code}}'],
          ['Department', '{{job.department}}'],
          ['Employment type', '{{job.employment_type}}'],
          ['Date of joining', '{{job.start_date}}'],
          ['Reporting to', '{{job.reports_to}}'],
          ['Place of work', '{{job.location}}'],
          ['Working hours', '{{job.working_hours}} ({{job.weekly_hours}} hours a week)'],
          ['Probation', '{{job.probation_months}}, ending {{job.probation_end_date}}'],
        ],
      },
      { type: 'h', text: 'Salary' },
      payTable,
      { type: 'p', text: 'In words: {{pay.salary_words}} per month. Salary is paid by {{pay.method}} {{pay.pay_day}}, after income tax and any other deductions required by law.' },
      { type: 'h', text: 'Conditions of this appointment' },
      {
        type: 'bullets',
        items: [
          'This appointment depends on satisfactory checks of your identity, qualifications and previous employment, and on the originals being produced when requested.',
          'During probation either party may end the employment by giving {{terms.notice_probation}} written notice, or salary in lieu of notice. After confirmation the notice period is {{terms.notice_confirmed}}.',
          'The Company will tell you in writing, before probation ends, whether your employment is confirmed. Probation does not exceed three months.',
          'You must keep Company and client information confidential, during and after your employment.',
          'Your employment is also governed by the Employment Contract and the Company policies in force from time to time. If this letter and the contract differ, the contract applies.',
        ],
      },
      { type: 'p', text: 'Please confirm your acceptance by signing a copy of this letter and returning it by **{{letter.accept_by}}**. After that date this offer lapses unless the Company extends it in writing.' },
      { type: 'p', text: 'Welcome to {{company.trading_name}}.' },
      {
        type: 'signatures',
        parties: [
          { heading: 'For {{company.trading_name}}', fields: [['Name', '{{signatory.name}}'], ['Designation', '{{signatory.title}}'], ['Signature', ''], ['Date', '']] },
          { heading: 'Accepted by the employee', intro: 'I have read and understood this letter and accept the appointment on these terms.', fields: [['Name', '{{employee.full_name}}'], ['CNIC', '{{employee.cnic}}'], ['Signature', ''], ['Date', '']] },
        ],
      },
    ],
  },
  {
    key: 'employment-contract',
    name: 'Employment Contract',
    reference: '{{contract.reference}}',
    initials: true,
    blocks: [
      { type: 'title', text: 'Employment Contract', sub: '{{job.designation}} · Reference {{contract.reference}}' },
      { type: 'p', text: 'This Employment Contract (the “Contract”) is made on **{{letter.issue_date}}** between:' },
      {
        type: 'parties',
        items: [
          { label: 'The Company', text: '**{{company.legal_name}}**, trading as {{company.trading_name}}, registration number {{company.registration_no}}, with its registered office at {{company.address}}.' },
          { label: 'The Employee', text: '**{{employee.full_name}}**, father’s name {{employee.father_name}}, holder of CNIC {{employee.cnic}}, residing at {{employee.address}}, {{employee.city}}.' },
        ],
      },
      { type: 'p', text: 'The Company and the Employee are each a “party” and together the “parties”. They agree as follows.' },
      { type: 'h', text: 'Summary of key terms' },
      {
        type: 'terms',
        rows: [
          ['Position', '{{job.designation}}, {{job.department}} department'],
          ['Employee code', '{{employee.code}}'],
          ['Employment type', '{{job.employment_type}}'],
          ['Commencement date', '{{job.start_date}}'],
          ['Probation', '{{job.probation_months}}, ending {{job.probation_end_date}}'],
          ['Monthly salary', '{{pay.salary}} (see Schedule A)'],
          ['Notice period', 'Probation: {{terms.notice_probation}}. Confirmed: {{terms.notice_confirmed}}.'],
        ],
      },
      { type: 'clause', title: 'Appointment and duties' },
      { type: 'sub', text: 'The Company employs the Employee as **{{job.designation}}**, reporting to {{job.reports_to}}.' },
      { type: 'sub', text: 'The Employee will carry out the duties of the position and other reasonable duties that match their skills, with proper care and in good faith.' },
      { type: 'sub', text: 'The Company may reasonably change reporting lines or duties. A change to salary or position is made only in writing.' },
      { type: 'clause', title: 'Commencement and term' },
      { type: 'sub', text: 'Employment starts on **{{job.start_date}}** and continues until ended under this Contract.' },
      { type: 'sub', text: 'No earlier service with another employer counts as service with the Company.' },
      { type: 'clause', title: 'Probation' },
      { type: 'sub', text: 'The first {{job.probation_months}} of employment are a probation period, ending on {{job.probation_end_date}}.' },
      { type: 'sub', text: 'Before probation ends the Company will tell the Employee in writing whether the employment is confirmed or ended. Probation does not exceed three months, and the effect of no written decision is as the law provides.' },
      { type: 'clause', title: 'Place and hours of work' },
      { type: 'sub', text: 'The usual place of work is {{job.location}}. The Company may require work at another reasonable location or remotely.' },
      { type: 'sub', text: 'Normal hours are {{job.working_hours}}, being {{job.weekly_hours}} hours a week. Additional hours and any overtime payment follow Company policy and applicable law.' },
      { type: 'clause', title: 'Salary, deductions and expenses' },
      { type: 'sub', text: 'The Company pays the salary in Schedule A by {{pay.method}} {{pay.pay_day}}.' },
      { type: 'sub', text: 'The Company deducts income tax and other amounts required by law. Any other deduction needs the Employee’s written agreement unless the law permits it.' },
      { type: 'sub', text: 'Salary is reviewed from time to time. A review does not guarantee an increase.' },
      { type: 'sub', text: 'Approved business expenses are reimbursed against receipts under Company policy.' },
      { type: 'clause', title: 'Leave and holidays' },
      { type: 'sub', text: 'The Employee is entitled to {{terms.annual_leave}} days of paid annual leave after twelve months of continuous service, {{terms.casual_leave}} days of casual leave and {{terms.sick_leave}} days of sick leave in each year, and to public holidays observed by the Company. Where the law gives a greater entitlement, the law applies.' },
      { type: 'sub', text: 'Leave is requested and approved under Company policy and the law.' },
      { type: 'clause', title: 'Conduct and conflicts of interest' },
      { type: 'sub', text: 'The Employee will follow Company policies, including those on conduct, anti-harassment, information security and attendance, as provided to them and updated from time to time.' },
      { type: 'sub', text: 'During employment the Employee will not take other paid work, or hold an interest that conflicts with the Company’s business, without prior written consent.' },
      { type: 'clause', title: 'Confidentiality' },
      { type: 'sub', text: '“Confidential Information” means non-public information of the Company or its clients, including source code, credentials, client data, pricing, business plans and personal data.' },
      { type: 'sub', text: 'The Employee will use Confidential Information only for their work and will not disclose it, during or after employment. This does not cover information that becomes public without the Employee’s fault, or disclosure required by law.' },
      { type: 'clause', title: 'Intellectual property' },
      { type: 'sub', text: 'All work, code, designs, documents and inventions created by the Employee in the course of employment, or using Company or client materials, belong to the Company or, where agreed, its client.' },
      { type: 'sub', text: 'The Employee assigns to the Company all rights in that work to the extent permitted by law and will sign any document reasonably needed to confirm this.' },
      { type: 'clause', title: 'Personal data and monitoring' },
      { type: 'sub', text: 'The Company processes the Employee’s personal data to manage the employment, pay salary and meet legal duties, and protects it against unauthorised access.' },
      { type: 'sub', text: 'Work systems may record activity as described in the Company’s monitoring policy, which the Employee is asked to read and accept separately.' },
      { type: 'clause', title: 'Company property' },
      { type: 'sub', text: 'Equipment, accounts and materials provided remain the property of the Company or its client. The Employee will take reasonable care of them and return them, and give up access, when employment ends or on request.' },
      { type: 'clause', title: 'Non-solicitation' },
      { type: 'sub', text: 'For {{terms.non_solicit_months}} after employment ends, the Employee will not directly solicit a client they dealt with, or a colleague, to leave the Company, to the extent such a restriction is enforceable under applicable law.' },
      { type: 'clause', title: 'Ending the employment' },
      { type: 'sub', text: 'Either party may end this Contract by written notice: {{terms.notice_probation}} during probation and {{terms.notice_confirmed}} after confirmation. A party may pay or forfeit salary in lieu of notice to the extent the law permits.' },
      { type: 'sub', text: 'The Company may end the employment without notice for serious misconduct, after following a fair process and any procedure required by law.' },
      { type: 'sub', text: 'On leaving, the Employee will hand over work properly. Final dues are settled after return of property, as permitted by law.' },
      { type: 'sub', text: 'Clauses on confidentiality, intellectual property and non-solicitation continue after employment ends.' },
      { type: 'clause', title: 'Disputes and governing law' },
      { type: 'sub', text: 'The parties will first try to resolve a dispute through good-faith discussion. This Contract is governed by {{company.governing_law}}, and the courts of {{company.courts}} have jurisdiction, subject to any forum the law requires.' },
      { type: 'clause', title: 'General' },
      { type: 'sub', text: 'This Contract, its schedules and the appointment letter are the whole agreement on the employment and replace earlier discussions.' },
      { type: 'sub', text: 'A change is valid only if made in writing and signed for the Company, and agreed by the Employee where the law requires it.' },
      { type: 'sub', text: 'If any part of this Contract is invalid, the rest remains in force. Nothing in it removes a right that the law does not allow to be waived.' },
      { type: 'sub', text: 'Notices are given in writing to the addresses above or to a later address given in writing.' },
      // Schedule A and the signatures stay together, so no signature page is ever detached from the terms.
      { type: 'h', text: 'Schedule A — Compensation', group: 'sign' },
      { ...payTable, group: 'sign' },
      { type: 'p', text: 'In words: {{pay.salary_words}} per month, before deductions required by law.', group: 'sign' },
      { type: 'h', text: 'Signatures', group: 'sign' },
      { type: 'p', text: 'Signed by the parties, who confirm they have read and understood this Contract and received a copy.', group: 'sign' },
      {
        type: 'signatures',
        group: 'sign',
        parties: [
          { heading: 'For the Company', fields: [['Name', '{{signatory.name}}'], ['Designation', '{{signatory.title}}'], ['Signature', ''], ['Date', '']] },
          { heading: 'Employee', fields: [['Name', '{{employee.full_name}}'], ['CNIC', '{{employee.cnic}}'], ['Signature', ''], ['Date', '']] },
        ],
      },
      {
        type: 'signatures',
        group: 'sign',
        parties: [
          { heading: 'Witness 1', fields: [['Name', ''], ['CNIC', ''], ['Signature', '']] },
          { heading: 'Witness 2', fields: [['Name', ''], ['CNIC', ''], ['Signature', '']] },
        ],
      },
    ],
  },
]
