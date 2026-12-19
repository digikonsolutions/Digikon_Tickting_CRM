// Why someone is writing to the client; matches ClientConversation::TOPICS in the API.
export const MESSAGE_TOPICS = [
  { value: 'need_information', label: 'Need information' },
  { value: 'need_access', label: 'Need access' },
  { value: 'need_file', label: 'Need a file' },
  { value: 'clarify', label: 'Clarify the requirement' },
  { value: 'problem', label: 'Problem found' },
  { value: 'delay', label: 'Delay' },
]

export const topicLabel = (topic) => MESSAGE_TOPICS.find((item) => item.value === topic)?.label ?? null

export const CONVERSATION_RULE = 'Keep the conversation here. Email addresses, phone numbers and chat or meeting links are not allowed. Logins go in Share access.'
