import BrandManager from '../components/BrandManager'

/** Owner (Super Admin) brands (/brands): all stores merged, labeled by store. */
export default function OwnerBrands() {
  return <BrandManager mode="owner" />
}
