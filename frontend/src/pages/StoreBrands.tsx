import { useParams } from 'react-router-dom'
import BrandManager from '../components/BrandManager'

/** Store dashboard brands (/:storeSlug/brands): this store only. */
export default function StoreBrands() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  return <BrandManager mode="store" storeSlug={storeSlug} />
}
