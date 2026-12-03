export function TaskTags({ tags }) {
  if (!tags?.length) return null
  return <span className="team-tags">{tags.map((tag) => <span key={tag}>{tag}</span>)}</span>
}
