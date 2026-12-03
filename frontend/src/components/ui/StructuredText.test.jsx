import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { StructuredText } from './StructuredText'
import { parseStructuredText } from './parseStructuredText'

describe('parseStructuredText', () => {
  it('turns "Label: value" lines into fields and keeps other lines as text', () => {
    expect(parseStructuredText('Service: Calendar\nWhat starts it: A form\n\nPlease be quick.\nThanks')).toEqual([
      { type: 'fields', fields: [{ label: 'Service', value: 'Calendar' }, { label: 'What starts it', value: 'A form' }] },
      { type: 'text', text: 'Please be quick.\nThanks' },
    ])
  })

  it('leaves a single labelled line, sentences, links and long openings alone', () => {
    for (const line of ['Note: please be quick', 'https://example.test/page', 'We tried it. Then: nothing happened', 'this is lower case: still text', 'One two three four five six seven: too long to be a label', 'Steps to reproduce:']) {
      expect(parseStructuredText(line)).toEqual([{ type: 'text', text: line }])
      expect(parseStructuredText(`${line}\n${line.toLowerCase()}`)).toEqual([{ type: 'text', text: `${line}\n${line.toLowerCase()}` }])
    }
  })

  it('has nothing to show for empty text', () => {
    expect(parseStructuredText(null)).toEqual([])
    expect(parseStructuredText('  \n ')).toEqual([])
  })
})

describe('StructuredText', () => {
  it('drops a field that repeats what is already on screen, and only when the value matches', () => {
    const { rerender } = render(<StructuredText text={'Service: Calendar\nTitle: Book a call'} omit={{ Service: 'Calendar' }} />)
    expect(screen.queryByText('Service')).not.toBeInTheDocument()
    expect(screen.getByText('Book a call')).toBeInTheDocument()
    rerender(<StructuredText text="Service: Something else" omit={{ Service: 'Calendar' }} />)
    expect(screen.getByText('Service: Something else')).toBeInTheDocument()
    rerender(<StructuredText text="Service: Calendar" omit={{ Service: 'Calendar' }} empty="Nothing more." />)
    expect(screen.getByText('Nothing more.')).toBeInTheDocument()
  })

  it('never renders user text as markup, and says when there is none', () => {
    const { rerender, container } = render(<StructuredText text={'Note: <img src=x onerror=alert(1)>'} />)
    expect(container.querySelector('img')).toBeNull()
    rerender(<StructuredText text="" empty="Nothing written." />)
    expect(screen.getByText('Nothing written.')).toBeInTheDocument()
  })
})
