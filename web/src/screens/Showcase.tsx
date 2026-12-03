import StarMap from '../result/StarMap'

/**
 * Пример отчёта на главной: та же звёздная карта, что и в настоящем результате, на выдуманных данных.
 * Рядом стоит подпись «Пример отчёта» (Home), экранному диктору карта называет себя сама.
 */
const SAMPLE = [
  { key: 'pattern', title: 'Визуальные паттерны', value: 10 / 12, dots: [true, true, true, true, true, false, true, true, true, true, false, true] },
  { key: 'num', title: 'Числовые закономерности', value: 6 / 8, dots: [true, true, true, false, true, true, false, true] },
  { key: 'logic', title: 'Логические выводы', value: 4 / 5, dots: [true, true, true, false, true] },
  { key: 'verbal', title: 'Вербальная логика', value: 1, dots: [true, true, true, true, true] },
]

export default function Showcase() {
  return <StarMap skills={SAMPLE} iq={124} percentile={95} />
}
