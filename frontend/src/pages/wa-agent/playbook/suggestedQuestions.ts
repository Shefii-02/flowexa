// Qualification question shape + ready-made sets (admission / technical support × new / existing customer). Shared by the playbook editor and WA Chat → Automations.

export type Question = {
  key: string
  question: string
  type?: 'text' | 'choice' | 'number'
  options?: string[]
  required?: boolean
  for?: 'all' | 'new' | 'existing'   // which customers it is asked to
  intent?: string                     // 'all' or an enquiry type, e.g. admission / technical_support
  validate?: 'none' | 'phone' | 'email' | 'number' | 'name' | 'date'   // how strictly the answer is checked before it is accepted
  invalid_reply?: string              // what to say when the answer is not valid
}

const makeQuestion = (key: string, question: string, intent: string, forWho: 'all' | 'new' | 'existing', extra: Partial<Question> = {}): Question => ({ key, question, intent, for: forWho, type: 'text', required: true, ...extra })

/** Ready-made question sets — added with one click, then edited like any other question. */
export const SUGGESTED_QUESTIONS: { label: string; items: Question[] }[] = [
  { label: 'Admission enquiry — new customer', items: [
    makeQuestion('full_name', 'May I know your full name?', 'admission', 'new'),
    makeQuestion('course_interest', 'Which course are you interested in?', 'admission', 'new'),
    makeQuestion('qualification', 'What is your highest qualification, and the year you completed it?', 'admission', 'new'),
    makeQuestion('preferred_mode', 'Do you prefer online or offline classes?', 'admission', 'new', { type: 'choice', options: ['Online', 'Offline'] }),
    makeQuestion('start_when', 'When would you like to start?', 'admission', 'new', { required: false }),
    makeQuestion('preferred_call_time', 'What is a good time for our counsellor to call you?', 'admission', 'new', { required: false }),
  ] },
  { label: 'Admission enquiry — existing customer', items: [
    makeQuestion('student_id', 'Please share your student / enrolment number or registered phone number.', 'admission', 'existing'),
    makeQuestion('new_course_interest', 'Which new course or batch would you like to join?', 'admission', 'existing'),
    makeQuestion('fee_or_batch_query', 'Is your question about the fee, the batch timing or the syllabus?', 'admission', 'existing', { type: 'choice', options: ['Fee', 'Batch timing', 'Syllabus', 'Other'] }),
    makeQuestion('preferred_call_time', 'What is a good time for our counsellor to call you?', 'admission', 'existing', { required: false }),
  ] },
  { label: 'Technical support — new customer', items: [
    makeQuestion('full_name', 'May I know your name?', 'technical_support', 'new'),
    makeQuestion('issue_summary', 'Please tell me briefly what problem you are facing.', 'technical_support', 'new'),
    makeQuestion('issue_since', 'Since when is this happening?', 'technical_support', 'new', { required: false }),
    makeQuestion('device_or_app', 'Which device / app / browser are you using?', 'technical_support', 'new'),
    makeQuestion('error_message', 'Is any error message shown? If yes, please type it or send a screenshot.', 'technical_support', 'new', { required: false }),
  ] },
  { label: 'Technical support — existing customer', items: [
    makeQuestion('account_id', 'Please share your registered phone number / student ID so I can find your account.', 'technical_support', 'existing'),
    makeQuestion('issue_summary', 'Please tell me what problem you are facing.', 'technical_support', 'existing'),
    makeQuestion('issue_since', 'Since when is this happening?', 'technical_support', 'existing', { required: false }),
    makeQuestion('device_or_app', 'Which device / app / browser are you using?', 'technical_support', 'existing'),
    makeQuestion('tried_steps', 'Have you already tried anything (restart, re-login, reinstall)?', 'technical_support', 'existing', { required: false }),
  ] },
]

