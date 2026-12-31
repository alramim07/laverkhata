import BrandManager from '../components/BrandManager'

/**
 * Store dashboard brands (/:storeSlug/brands): the same owner-wide shared
 * list as the owner page. Managers can add/edit; only the owner can remove.
 */
export default function StoreBrands() {
  return <BrandManager mode="store" />
}
